<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\ListParameters;
use App\Application\PageSize;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\StoredFile;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Tests\Application\Access\Readers;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;

final class RunMigrationsTest extends ObjectsConformanceTestCase
{
    /** What the type "contract" is before. */
    private const array FORMER = [
        ['name' => 'number', 'kind' => 'text', 'max_length' => 20, 'required' => true, 'filterable' => true],
        ['name' => 'size', 'kind' => 'text', 'max_length' => 20],
        ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'clear'],
        ['name' => 'scan', 'kind' => 'file'],
        ['name' => 'old_scan', 'kind' => 'file'],
        ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'town', 'kind' => 'text', 'max_length' => 50]]],
        ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20, 'filterable' => true]],
    ];

    /** And after. */
    private const array NEW = [
        ['name' => 'no', 'kind' => 'text', 'max_length' => 20, 'required' => true, 'filterable' => true],
        ['name' => 'size', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'],
        ['name' => 'document', 'kind' => 'file'],
        ['name' => 'town', 'kind' => 'text', 'max_length' => 50],
        ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20]],
        ['name' => 'label', 'kind' => 'text', 'max_length' => 80],
    ];

    private const array LOOKUPS = [['equal' => ['no'], 'sort' => 'size']];

    private const array STEPS = [
        ['rename' => ['from' => 'number', 'to' => 'no']],
        ['cast' => ['field' => 'size', 'on_error' => 'null']],
        ['rename' => ['from' => 'scan', 'to' => 'document']],
        ['cast' => ['field' => 'unit']],
        ['remove' => ['field' => 'old_scan']],
        ['move' => ['from' => 'place.town', 'to' => 'town']],
        ['remove' => ['field' => 'place']],
        ['set' => ['field' => 'label', 'value' => 'old.number ~ " " ~ old.place.town']],
    ];

    public function testATypeThatWasMigratedIsLikeOneThatIsNew(): void
    {
        // GIVEN
        $this->fill();
        $this->define('book', self::NEW, lookups: self::LOOKUPS);
        $registry = 'SELECT id, rev, deleted, created_at, created_by, updated_at, updated_by FROM data_contract_objects ORDER BY id';
        $before = [$this->connection->fetchAllNumeric($registry), $this->connection->fetchAllNumeric('SELECT * FROM data_contract_changes ORDER BY seq'), $this->type('contract')->createdAt];
        $migrator = new Migrator($this->connection);

        // WHEN
        $id = $this->start($migrator);
        $states = $this->states($migrator);

        // THEN
        self::assertSame(['waiting', 'copying', 'completing', 'switched'], $states);
        $type = $this->type('contract');
        self::assertSame('2.0', $type->version->toString());
        self::assertEquals($before, [$this->connection->fetchAllNumeric($registry), $this->connection->fetchAllNumeric('SELECT * FROM data_contract_changes ORDER BY seq'), $type->createdAt]);
        self::assertSame(self::migrated(), $this->contents());
        $job = $migrator->find('contract', $id);
        self::assertSame([5, 5, 0, ['label' => 2, 'size' => 1]], [$job->total, $job->copied, $job->failed, self::sorted($job->emptied)]);
        self::assertSame($this->tablesOf('book', 1), $this->tablesOf('contract', 2));
        self::assertSame([['document', 'stored'], ['old_scan', 'left']], $this->connection->fetchAllNumeric('SELECT field, state FROM data_contract_files ORDER BY id'));

        // WHEN
        $found = $this->listObjects()(Readers::ofAll('contract', 'unit'), new TypeName('contract'), new ListParameters('no', "no == 'c-1' and size > 5", 'id', '', new PageSize(10)));
        self::assertFalse($this->write($this->connection, 'contract', 3, '{"no":"new","size":3}'));
        self::assertTrue($this->write($this->connection, 'contract', 9, '{"no":"nine"}'));
        $this->delete($this->connection, 'contract', 2);

        // THEN
        self::assertCount(1, $found->objects);
        self::assertSame('{"no":"new","size":3}', $this->contentOf('contract', 3));
        self::assertNull($this->contentOf('contract', 2));
    }

    /** Whatever was done when it broke off, objects are read as before, and the next run ends where one that was not disturbed does. */
    public function testARunThatWasInterruptedIsGoneOnWith(): void
    {
        // GIVEN
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $former = null;
        $statements = 0;

        for ($finished = false; !$finished; ++$statements) {
            $this->fill();
            $former ??= $this->contents();
            $id = $this->start(new Migrator($this->connection));
            $breaking->statementsLeft = $statements;
            $finished = true;

            // WHEN
            foreach (new Migrator($breaking)->steps() as $progress) {
                $finished = $progress->failure === null;
            }

            $breaking->statementsLeft = null;
            $breaking->close();
            $isSwitched = $this->type('contract')->version->toString() === '2.0';

            // THEN
            self::assertSame($isSwitched ? self::migrated() : $former, $this->contents(), \sprintf('After %d statements.', $statements));

            // WHEN
            new Migrator($this->connection)->run();

            // THEN
            self::assertSame(self::migrated(), $this->contents(), \sprintf('After %d statements.', $statements));
            $job = new Migrator($this->connection)->find('contract', $id);
            self::assertSame([MigrationState::Switched, 5, 5, 0, ['label' => 2, 'size' => 1]], [$job->state, $job->total, $job->copied, $job->failed, self::sorted($job->emptied)]);
            array_map($this->forgetType(...), ['contract', 'unit']);
        }

        self::assertGreaterThan(30, $statements);
    }

    public function testObjectsThatDoNotPassStopTheSwitchAndNothingElse(): void
    {
        // GIVEN
        $this->fill();
        $migrator = new Migrator($this->connection);
        $id = $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => 'number', 'kind' => 'text', 'max_length' => 3], ['name' => 'size', 'kind' => 'integer'], ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20]]])], [
            ['cast' => ['field' => 'number']], ['cast' => ['field' => 'size']], ...array_map(static fn(string $field): array => ['remove' => ['field' => $field]], ['unit', 'scan', 'old_scan', 'place']),
        ]);

        // WHEN
        $migrator->run();
        $job = $migrator->find('contract', $id);

        // THEN
        self::assertSame([MigrationState::Blocked, 3, 2], [$job->state, $job->copied, $job->failed]);
        self::assertSame('1.0', $this->type('contract')->version->toString());
        self::assertSame([2 => ['/size mapping.type'], 5 => ['/number object.value_not_valid']], $migrator->failures('contract', $id));

        // WHEN
        $migrator->run();

        // THEN
        self::assertEquals($job, $migrator->find('contract', $id));

        // WHEN
        $migrator->abandon('contract', $id);

        // THEN
        self::assertTrue($this->write($this->connection, 'contract', 9, '{"number":"nine"}'));
        self::assertSame([], $this->tablesOf('contract', 2));
        self::assertCount(2, $migrator->failures('contract', $id));
    }

    /**
     * As one statement for all of them, MariaDB would not take the first, and the second would not fit in the memory.
     *
     * @param list<string> $copies fields that get the text too
     */
    #[TestWith([500, 19_000, 'ż', ['copy_0'], 3])]
    #[TestWith([12, 1_000_000, 'a', ['copy_0', 'copy_1', 'copy_2'], 6])]
    #[TestWith([12, 1_000_000, '😀', [], 6])]
    #[TestWith([500, 19_000, 'a', ['c0', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8'], 22])]
    public function testMuchTextIsCopiedInPortions(int $objects, int $characters, string $character, array $copies, int $portions): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'note', 'kind' => 'text']]);
        $document = json_encode(['note' => str_repeat($character, $characters)], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);

        foreach (range(1, $objects) as $number) {
            $this->write($this->connection, 'contract', $number, $document);
        }

        // The connection of the kernel keeps every statement, to be looked at in a browser.
        $own = $this->otherConnection();
        $migrator = new Migrator($own);
        $fields = array_map(static fn(string $name): array => self::described(['name' => $name, 'kind' => 'text']), ['text', ...$copies]);
        $id = $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => $fields, 'versioned' => true], [
            ['rename' => ['from' => 'note', 'to' => 'text']], ...array_map(static fn(string $name): array => ['set' => ['field' => $name, 'value' => 'old.note']], $copies),
        ]);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        // WHEN
        $copied = 0;

        foreach ($migrator->steps() as $progress) {
            self::assertNull($progress->failure, (string) $progress->failure?->getMessage());
            $copied += $progress->objects > 0 ? 1 : 0;
        }

        // THEN
        self::assertSame([MigrationState::Switched, $objects], [$migrator->find('contract', $id)->state, $migrator->find('contract', $id)->copied]);
        self::assertGreaterThanOrEqual($portions, $copied);
        self::assertLessThan(60_000_000, memory_get_peak_usage() - $before);
        self::assertSame($characters * \strlen($character) * (1 + \count($copies)), substr_count((string) $this->contentOf('contract', $objects), $character) * \strlen($character));
        $own->close();
    }

    /** It could not be sent back as it is read. */
    public function testAnObjectThatGetsLargerThanOneThatCanBeWrittenDoesNotPass(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'note', 'kind' => 'text']]);

        foreach ([1 => 1_000_000, 2 => 1_000_000 - 1_000] as $number => $characters) {
            $this->write($this->connection, 'contract', $number, json_encode(['note' => str_repeat("'😀", intdiv($characters, 2))], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        }

        $migrator = new Migrator($this->connection);
        $fields = array_map(static fn(string $name): array => self::described(['name' => $name, 'kind' => 'text']), ['note', 'more']);
        $id = $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => $fields], [['set' => ['field' => 'more', 'value' => 'length(old.note) > 999000 ? old.note : null']]]);

        // WHEN
        $migrator->run();

        // THEN
        self::assertSame([1 => [' object.too_large']], $migrator->failures('contract', $id));
        self::assertSame(1, $migrator->find('contract', $id)->copied);
    }

    public function testOneThatFailsOnEveryRunKeepsNobodyWaitingAndSaysWhy(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'title', 'kind' => 'text']]);
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->write($this->connection, 'contract', 1, '{}');
        $this->write($this->connection, 'unit', 1, '{}');
        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $migrator = new Migrator($this->connection);
        [$first, $second] = array_map(static fn(string $type): MigrationId => $migrator->start(['name' => $type, 'description' => 'A type.', 'fields' => [self::described(['name' => 'name', 'kind' => 'text'])]], [['rename' => ['from' => 'title', 'to' => 'name']]]), ['contract', 'unit']);
        // Two statements say that it is begun.
        $breaking->statementsLeft = 2;
        $breaking->failure = new \Error('There is no memory left.');
        $seen = [];

        // WHEN
        try {
            iterator_to_array(new Migrator($breaking)->steps(), false);
            self::fail('It did not die.');
        } catch (\Error $error) {
            self::assertSame($breaking->failure, $error);
        }

        // WHEN
        try {
            foreach (new Migrator($breaking)->steps() as $progress) {
                $seen[] = $progress->migration->type->value;
                $breaking->statementsLeft = $progress->migration->state === MigrationState::Switched ? 2 : null;
            }

            self::fail('It did not die.');
        } catch (\Error $error) {
            self::assertSame($breaking->failure, $error);
        }

        // THEN
        self::assertSame(['unit'], array_values(array_unique($seen)));
        self::assertSame(MigrationState::Switched, $migrator->find('unit', $second)->state);
        self::assertSame([MigrationState::Waiting, 'The last run ended here without a word, as one does that is killed or needs more memory than it may use.'], [$migrator->find('contract', $first)->state, $migrator->find('contract', $first)->trouble]);

        // WHEN
        $breaking->statementsLeft = 2;
        $breaking->failure = new \RuntimeException('There is no room left.');
        iterator_to_array(new Migrator($breaking)->steps(), false);

        // THEN
        self::assertSame('There is no room left.', $migrator->find('contract', $first)->trouble);

        // WHEN
        $migrator->run();

        // THEN
        self::assertSame([MigrationState::Switched, null], [$migrator->find('contract', $first)->state, $migrator->find('contract', $first)->trouble]);
    }

    public function testALookAfterTheConnectionWasLostHasANewOne(): void
    {
        // GIVEN
        $this->fill();
        $own = $this->otherConnection();
        $id = $this->start(new Migrator($this->connection));
        $lost = new Migrator($own);
        $platform = $this->connection->getDatabasePlatform();

        if (!$platform instanceof SQLitePlatform) {
            $isPostgres = $platform instanceof PostgreSQLPlatform;
            /** @var int|numeric-string $process */
            $process = $own->fetchOne($isPostgres ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()');
            $this->connection->executeStatement(\sprintf($isPostgres ? 'SELECT pg_terminate_backend(%d)' : 'KILL %d', $process));

            // WHEN
            try {
                $lost->run();
                self::fail('The connection is there.');
            } catch (DriverException) {
            }
        }

        // WHEN
        $lost->run();

        // THEN
        self::assertSame(MigrationState::Switched, $lost->find('contract', $id)->state);
    }

    private function fill(): void
    {
        $this->define('unit', [['name' => 'title', 'kind' => 'text']]);
        $this->write($this->connection, 'unit', 1, '{}');
        $type = $this->define('contract', self::FORMER);

        foreach ([[1, 'scan'], [2, 'old_scan']] as [$number, $field]) {
            $file = StoredFile::upload(new FileId(self::id($number)), new FieldPath($field), new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-30')));
            $file->complete();
            new DbalFileRepository($this->connection)->add($type, $file);
        }

        $this->write($this->connection, 'contract', 1, \sprintf('{"number":"c-1","size":"12","unit":"%1$s","scan":"%1$s","old_scan":"%2$s","place":{"town":"Łódź"},"tags":["b","a"]}', self::id(1), self::id(2)), 'anna');
        $this->write($this->connection, 'contract', 2, '{"number":"c-2","size":"large","tags":["x"]}');
        $this->write($this->connection, 'contract', 3, '{"number":"c-3"}');
        $this->write($this->connection, 'contract', 3, '{"number":"c-3","size":"3"}', 'jan', '13:00:00');
        $this->write($this->connection, 'contract', 4, '{"number":"c-4"}');
        $this->delete($this->connection, 'contract', 4);
        $this->write($this->connection, 'contract', 5, '{"number":"c-55","place":{"town":"Kielce"}}');
        $this->write($this->connection, 'contract', 6, '{"number":"c-6","place":{"town":"Lublin"}}');
    }

    /** @return array<int, string|null> */
    private static function migrated(): array
    {
        return [
            1 => \sprintf('{"no":"c-1","size":12,"unit":"%1$s","document":"%1$s","town":"Łódź","tags":["b","a"],"label":"c-1 Łódź"}', self::id(1)),
            2 => '{"no":"c-2","tags":["x"]}',
            3 => '{"no":"c-3","size":3}',
            4 => null,
            5 => '{"no":"c-55","town":"Kielce","label":"c-55 Kielce"}',
            6 => '{"no":"c-6","town":"Lublin","label":"c-6 Lublin"}',
        ];
    }

    private function start(Migrator $migrator): MigrationId
    {
        return $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), self::NEW), 'lookups' => self::LOOKUPS], self::STEPS);
    }

    /** @return list<string> each state once, in their order */
    private function states(Migrator $migrator): array
    {
        $states = ['waiting'];

        foreach ($migrator->steps() as $progress) {
            if ($progress->failure !== null) {
                throw $progress->failure;
            }

            $states[] = $progress->migration->state->value;
        }

        return array_values(array_unique($states));
    }

    /** @return array<int, string|null> */
    private function contents(): array
    {
        $contents = [];

        foreach (range(1, 6) as $number) {
            $contents[$number] = $this->contentOf('contract', $number);
        }

        return $contents;
    }

    /** @return array<string, mixed> the tables of one version, as if it were the first */
    private function tablesOf(string $type, int $major): array
    {
        $tables = [];

        foreach ($this->tables($type) as $name => $table) {
            if (str_starts_with($name, 'data_v' . $major)) {
                $tables[str_replace('data_v' . $major, 'data_v', $name)] = $table;
            }
        }

        return $tables;
    }

    /**
     * @param iterable<string, int> $counts
     *
     * @return array<string, int>
     */
    private static function sorted(iterable $counts): array
    {
        $counts = iterator_to_array($counts);
        ksort($counts);

        return $counts;
    }
}
