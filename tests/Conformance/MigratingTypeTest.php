<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Files\FileUpload;
use App\Application\Files\LocalFile;
use App\Application\Files\UploadFile;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\QueryFinding;
use App\Application\PageSize;
use App\Application\Types\ChangeLookups;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\SentLookups;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Migrations\Exception\MigrationAlreadySwitched;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalGrowingTables;
use App\Infrastructure\Persistence\DbalMigrationLock;
use App\Infrastructure\Persistence\DbalTypeIndexes;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Persistence\TypeGate;
use App\Infrastructure\Storage\FilesystemFactory;
use App\Infrastructure\Storage\FinfoContentInspector;
use App\Infrastructure\Storage\FlysystemFileStorage;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class MigratingTypeTest extends ObjectsConformanceTestCase
{
    private const array REST = [
        ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'clear'],
        ['name' => 'partner', 'kind' => 'reference', 'to' => 'partner', 'on_delete' => 'cascade', 'required' => true, 'filterable' => true],
        ['name' => 'scan', 'kind' => 'file'],
    ];

    private Migrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->define('partner', [['name' => 'title', 'kind' => 'text']]);
        $this->define('contract', [['name' => 'title', 'kind' => 'text', 'max_length' => 20], ...self::REST], versioned: true);
        $this->define('note', [['name' => 'on', 'kind' => 'reference', 'to' => 'contract', 'on_delete' => 'cascade', 'required' => true]]);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'unit', $number, '{}');
            $this->write($this->connection, 'partner', $number, '{}');
        }

        $this->write($this->connection, 'contract', 1, \sprintf('{"title":"one","unit":"%1$s","partner":"%1$s"}', self::id(1)));
        $this->write($this->connection, 'contract', 2, \sprintf('{"title":"two","partner":"%1$s"}', self::id(1)));
        $this->write($this->connection, 'contract', 3, \sprintf('{"title":"three","partner":"%1$s"}', self::id(1)));
        $this->delete($this->connection, 'contract', 3);
        $this->migrator = new Migrator($this->connection);
    }

    #[TestWith(['waiting'])]
    #[TestWith(['copying'])]
    #[TestWith(['completing'])]
    public function testNobodyWritesTheObjectsOfATypeOnItsWay(string $state): void
    {
        // GIVEN
        $before = [$this->contentOf('contract', 1), $this->contentOf('contract', 2), $this->contentOf('contract', 3)];
        $id = $this->start();
        $this->runUntil($state);
        $writes = [
            'a change' => fn(): bool => $this->write($this->connection, 'contract', 1, \sprintf('{"title":"x","partner":"%s"}', self::id(1))),
            'a creation' => fn(): bool => $this->write($this->connection, 'contract', 9, \sprintf('{"title":"x","partner":"%s"}', self::id(1))),
            'the same again' => fn(): bool => $this->write($this->connection, 'contract', 1, (string) $before[0]),
            'a deletion' => fn(): int => $this->delete($this->connection, 'contract', 1),
            'an erasure' => fn(): int => $this->delete($this->connection, 'contract', 3),
            'a restoration' => fn(): int => $this->restore('contract', 3, 1, 'anna', '15:00:00'),
            'an upload' => $this->upload(...),
            'the deletion of one it points at' => fn(): int => $this->delete($this->connection, 'unit', 1),
            'the deletion of one it depends on' => fn(): int => $this->delete($this->connection, 'partner', 1),
            'a compatible change of the type' => fn(): object => $this->changeType(self::definitionOf('contract', [['name' => 'title', 'kind' => 'text', 'max_length' => 30], ...self::REST], versioned: true)),
            'other lookups' => $this->changeLookups(...),
            'another migration' => $this->start(...),
        ];

        foreach ($writes as $name => $write) {
            // WHEN
            try {
                $write();
                self::fail($name . ' was accepted.');
            } catch (TypeIsMigrating $refusal) {
                // THEN
                self::assertStringContainsString($id->value, $refusal->getMessage());
            }
        }

        self::assertSame($before, [$this->contentOf('contract', 1), $this->contentOf('contract', 2), $this->contentOf('contract', 3)]);
        self::assertSame(2, $this->delete($this->connection, 'unit', 2));
        self::assertTrue($this->write($this->connection, 'note', 1, \sprintf('{"on":"%s"}', self::id(1))));

        // WHEN
        $this->migrator->run();

        // THEN
        self::assertSame(\sprintf('{"name":"one","unit":"%1$s","partner":"%1$s"}', self::id(1)), $this->contentOf('contract', 1));
        self::assertSame(2, $this->delete($this->connection, 'partner', 1));
        self::assertSame([null, null], [$this->contentOf('contract', 1), $this->contentOf('note', 1)]);
    }

    #[TestWith(['waiting'])]
    #[TestWith(['copying'])]
    #[TestWith(['completing'])]
    public function testAnAbandonedMigrationLeavesNothing(string $state): void
    {
        // GIVEN
        $tables = $this->tables('contract');
        $id = $this->start();
        $this->runUntil($state);

        // WHEN
        $this->migrator->abandon('contract', $id);
        $this->migrator->abandon('contract', $id);

        // THEN
        self::assertSame($tables, array_diff_key($this->tables('contract'), ['data_rejected' => true]));
        self::assertSame([MigrationState::Abandoned, false], [$this->migrator->find('contract', $id)->state, $this->migrator->find('contract', $id)->hasTables]);
        self::assertFalse($this->write($this->connection, 'contract', 1, \sprintf('{"title":"x","partner":"%s"}', self::id(1))));
        self::assertSame(3, $this->restore('contract', 3, 1, 'anna', '15:00:00'));

        // WHEN
        $second = $this->start();
        $this->migrator->run();

        // THEN
        self::assertSame(MigrationState::Switched, $this->migrator->find('contract', $second)->state);
        self::assertSame('{"name":"x","partner":"' . self::id(1) . '"}', $this->contentOf('contract', 1));
        $this->expectException(MigrationAlreadySwitched::class);
        $this->migrator->abandon('contract', $second);
    }

    public function testAMigrationCanBeAbandonedWhileSomebodyWorksOnIt(): void
    {
        // GIVEN
        $id = $this->start();
        $other = $this->otherConnection();
        $states = [];

        // WHEN
        foreach (new Migrator($other)->steps() as $progress) {
            self::assertNull($progress->failure);
            $states[] = $progress->migration->state;

            if ($progress->migration->state === MigrationState::Copying) {
                $this->migrator->abandon('contract', $id);
                self::assertTrue($this->migrator->find('contract', $id)->hasTables);
            }
        }

        $other->close();

        // THEN
        self::assertSame([MigrationState::Copying, MigrationState::Abandoned], array_values(array_unique($states, \SORT_REGULAR)));
        self::assertFalse($this->migrator->find('contract', $id)->hasTables);
        self::assertSame([], array_filter(array_keys($this->tables('contract')), static fn(string $name): bool => str_starts_with($name, 'data_v2')));
        self::assertNull($this->type('contract')->migration);
    }

    public function testAWriteThatHasBegunEndsBeforeTheTypeIsClosed(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
        new TypeGate($this->connection)->enter(new TypeName('contract'));

        // WHEN
        try {
            $this->startOn(new Migrator($other, seconds: 1));
            self::fail('It did not wait.');
        } catch (DefinitionLockTaken) {
        }

        // THEN
        self::assertNull($this->type('contract')->migration);

        // WHEN
        $this->connection->rollBack();
        $id = $this->startOn(new Migrator($other));
        $other->close();

        // THEN
        self::assertEquals($id, $this->type('contract')->migration);
    }

    /** The lock of a run goes with its connection, which it may not have noticed yet. */
    public function testAPortionIsNotCopiedTwiceWhenAnotherRunTookOver(): void
    {
        // GIVEN
        $id = $this->start();
        $own = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $other = $this->otherConnection();
        $steps = new Migrator($own)->steps();
        self::assertSame([MigrationState::Copying, 0], [$steps->current()->migration->state, $steps->current()->migration->copied]);
        $own->afterTheFirst = static function () use ($own, $other): void {
            new DbalMigrationLock($own)->release(new TypeName('contract'));
            // With SQLite the lock is a file.
            $file = \sprintf('%s-migration-contract', $own->getParams()['path'] ?? '');
            !is_file($file) || unlink($file);
            $portions = 0;

            foreach (new Migrator($other)->steps() as $progress) {
                self::assertSame([null, 2], [$progress->failure, $progress->objects]);
                ++$portions;

                break;
            }

            self::assertSame(1, $portions);
        };

        // WHEN
        $steps->next();

        // THEN
        self::assertSame([null, 2], [$steps->current()->failure, $steps->current()->migration->copied]);

        // WHEN
        while ($steps->valid()) {
            self::assertNull($steps->current()->failure);
            $steps->next();
        }

        // THEN
        self::assertSame([MigrationState::Switched, 2], [$this->migrator->find('contract', $id)->state, $this->migrator->find('contract', $id)->copied]);
        $own->close();
        $other->close();
    }

    public function testTwoRunsDoNotWorkOnTheSameType(): void
    {
        // GIVEN
        $id = $this->start();
        $first = $this->migrator->steps();
        $first->current();
        $second = $this->migrator->start(['name' => 'unit', 'description' => 'A type.', 'fields' => [self::described(['name' => 'name', 'kind' => 'text'])]], [['rename' => ['from' => 'title', 'to' => 'name']]]);
        $other = $this->otherConnection();

        // WHEN
        new Migrator($other)->run();
        $other->close();

        // THEN
        self::assertSame([MigrationState::Copying, MigrationState::Switched], [$this->migrator->find('contract', $id)->state, $this->migrator->find('unit', $second)->state]);

        // WHEN
        while ($first->valid()) {
            $first->next();
        }

        // THEN
        self::assertSame(MigrationState::Switched, $this->migrator->find('contract', $id)->state);
    }

    /** A page in the order of the ids goes on, and one in the order of a field would mix two orders. */
    public function testAListGoesOnAcrossASwitch(): void
    {
        // GIVEN
        $page = fn(string $cursor, string $sort = ''): ObjectPage => $this->listObjects()(Readers::ofAll('contract', 'unit'), new TypeName('contract'), new ListParameters('', '', $sort, $cursor, new PageSize(1)));
        $first = $page('');
        $sorted = $page('', 'partner');
        self::assertSame(self::id(2), $page((string) $sorted->next, 'partner')->objects->last()?->view->id->value);
        $this->start();
        $this->migrator->run();

        // WHEN
        $second = $page((string) $first->next);

        // THEN
        self::assertSame(self::id(2), $second->objects->last()?->view->id->value);
        self::assertNull($second->next);

        try {
            $page((string) $sorted->next, 'partner');
            self::fail('The list went on.');
        } catch (QueryNotValid $refusal) {
            self::assertSame(['cursor query.not_valid'], array_map(static fn(QueryFinding $one): string => $one->parameter . ' ' . $one->code, $refusal->findings));
        }
    }

    private function start(): MigrationId
    {
        return $this->startOn($this->migrator);
    }

    private function startOn(Migrator $migrator): MigrationId
    {
        return $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => 'name', 'kind' => 'text', 'max_length' => 20], ...self::REST]), 'versioned' => true], [['rename' => ['from' => 'title', 'to' => 'name']]]);
    }

    private function runUntil(string $state): void
    {
        foreach ($state === 'waiting' ? [] : $this->migrator->steps() as $progress) {
            self::assertNull($progress->failure);

            if ($progress->migration->state->value === $state) {
                return;
            }
        }
    }

    private function upload(): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);

        try {
            return new UploadFile(
                new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser())),
                new DbalWriteTransaction($this->connection, 1),
                new DbalFileRepository($this->connection),
                new FlysystemFileStorage(FilesystemFactory::create('file:///tmp/files')),
                new FinfoContentInspector(),
                new MockClock(),
            )(new TypeName('contract'), new FileId(self::id(1)), 'scan', new FileUpload(new FileName('a.txt'), new MediaType('text/plain'), new LocalFile($path)), new CallerIdentity('anna'));
        } finally {
            unlink($path);
        }
    }

    private function changeLookups(): void
    {
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        new ChangeLookups(new GetType($types), new TypeDefinitionParser(), new DbalDefinitionLock($this->connection), $types, new DbalGrowingTables($this->connection), new DbalTypeIndexes($this->connection), new MockClock(), new RememberedChanges())(new TypeName('contract'), new SentLookups('{"lookups":[]}'));
    }
}
