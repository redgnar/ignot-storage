<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\AuditEntry;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\PageSize;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalAuditReader;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

/** What becomes of everything that belongs to the objects beside their content. */
final class MigratedObjectsTest extends ObjectsConformanceTestCase
{
    private const array TITLE = ['name' => 'title', 'kind' => 'text', 'max_length' => 50];

    /** @param int $moment how often the time is asked for before the object goes, while the version is switched */
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function testNothingPointsAtAnObjectThatWasDeletedMeanwhile(int $moment): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE]);
        array_map(fn(int $number): bool => $this->write($this->connection, 'unit', $number, '{}'), [1, 2, 3]);
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, \sprintf('{"title":"%s"}', self::id(1)));
        $this->write($this->connection, 'contract', 2, \sprintf('{"title":"%s"}', self::id(2)));
        $other = $this->otherConnection();

        if ($this->isSqlite()) {
            $other->executeStatement('PRAGMA busy_timeout = 50');
        }

        $asked = 0;
        $isGone = false;
        /** @var list<MigrationId> $started */
        $started = [];
        $clock = self::clock('12:00:00', function () use (&$asked, &$isGone, &$started, $other, $moment): void {
            $isCompleting = array_any($started, static fn(MigrationId $id): bool => new Migrator($other)->find('contract', $id)->state === MigrationState::Completing);

            if ($moment === 0 || $isGone || !$isCompleting || ++$asked < $moment) {
                return;
            }

            try {
                $this->delete($other, 'unit', 1);
                $isGone = true;
            } catch (\Exception) {
                // The switch holds it already.
            }
        });
        $id = $this->start(['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'], [['set' => ['field' => 'unit', 'value' => 'old.title']], ['remove' => ['field' => 'title']]]);
        $started = [$id];

        // WHEN
        foreach (new Migrator($this->connection, $clock)->steps() as $progress) {
            self::assertNull($progress->failure, (string) $progress->failure);

            if ($moment === 0 && $progress->migration->state === MigrationState::Copying && $progress->migration->copied === 2 && !$isGone) {
                $isGone = $this->delete($this->connection, 'unit', 1) > 0;
                // One that comes back is there.
                $this->delete($this->connection, 'unit', 3);
            }
        }

        $other->close();
        $migrator = new Migrator($this->connection);
        $job = $migrator->find('contract', $id);

        // THEN
        if ($isGone) {
            self::assertSame([MigrationState::Blocked, 1, 1, [1 => ['/unit object.no_such_target']]], [$job->state, $job->copied, $job->failed, $migrator->failures('contract', $id)]);
            self::assertStringContainsString('deleted', (string) $job->obstacle);
            self::assertSame('1.0', $this->type('contract')->version->toString());
        } else {
            self::assertSame(MigrationState::Switched, $job->state);
            $this->expectException(ObjectReferenced::class);
            $this->delete($this->connection, 'unit', 1);
        }

        self::assertTrue($isGone || $this->isSqlite());
    }

    /** When it was started, the definition fitted those of the other types. */
    public function testAnotherTypeThatWasChangedMeanwhileStopsTheSwitch(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE]);
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'required' => true];
        $this->define('contract', [$unit]);
        $id = $this->start(['on_delete' => 'cascade'] + $unit, [['cast' => ['field' => 'unit']]]);

        // WHEN
        $this->changeType(self::definitionOf('unit', [self::TITLE, ['name' => 'contract', 'kind' => 'text']]));
        new Migrator($this->connection)->run();

        // THEN
        $job = new Migrator($this->connection)->find('contract', $id);
        self::assertSame([MigrationState::Blocked, 0, 'An object of the type "unit" shows what depends on it by the name of the type, and it already has a "contract".'], [$job->state, $job->failed, $job->obstacle]);
        self::assertSame('1.0', $this->type('contract')->version->toString());
    }

    public function testAFileIsFoundAlsoWhenANewerRevisionHasItsIdInAnotherField(): void
    {
        // GIVEN
        $type = $this->define('contract', [self::TITLE, ['name' => 'scan', 'kind' => 'file']], versioned: true);
        $file = StoredFile::upload(new FileId(self::id(1)), new FieldPath('scan'), new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));
        $file->complete();
        new DbalFileRepository($this->connection)->add($type, $file);
        $this->write($this->connection, 'contract', 1, \sprintf('{"scan":"%s"}', self::id(1)));

        // WHEN
        $this->write($this->connection, 'contract', 1, \sprintf('{"title":"%s"}', self::id(1)));

        // THEN
        self::assertNotNull($this->fileReader()->find(VisibleType::everything($type), new FileId(self::id(1))));
    }

    #[TestWith([false, 'removing'])]
    #[TestWith([true, 'stored'])]
    public function testFilesGoWithTheTablesThatNamedThem(bool $versioned, string $after): void
    {
        // GIVEN
        $type = $this->define('contract', [self::TITLE, ['name' => 'scan', 'kind' => 'file'], ['name' => 'photo', 'kind' => 'file']], versioned: $versioned);
        $files = new DbalFileRepository($this->connection);

        foreach (['scan', 'photo'] as $index => $field) {
            $file = StoredFile::upload(new FileId(self::id($index + 1)), new FieldPath($field), new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64))), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31')));
            $file->complete();
            $files->add($type, $file);
        }

        $this->write($this->connection, 'contract', 1, \sprintf('{"scan":"%s","photo":"%s"}', self::id(1), self::id(2)));
        $id = $this->start(['name' => 'photo', 'kind' => 'file'], [['remove' => ['field' => 'title']], ['remove' => ['field' => 'scan']]], $versioned);
        $state = fn(int $number): ?FileState => $files->find($this->type('contract'), new FileId(self::id($number)))?->state;

        // WHEN
        new Migrator($this->connection)->run();
        new Migrator($this->connection, new MockClock('2027-01-07 09:59:59'))->run();

        // THEN
        self::assertSame([$versioned ? 'stored' : 'left', 'stored'], [$state(1)?->value, $state(2)?->value]);
        self::assertArrayHasKey('data_v1', $this->tables('contract'));

        // WHEN
        new Migrator($this->connection, new MockClock('2027-01-07 10:00:00'))->run();

        // THEN
        self::assertSame([$after, 'stored'], [$state(1)?->value, $state(2)?->value]);
        self::assertArrayNotHasKey('data_v1', $this->tables('contract'));
        self::assertFalse(new Migrator($this->connection)->find('contract', $id)->hasTables);
        self::assertSame(\sprintf('{"photo":"%s"}', self::id(2)), $this->contentOf('contract', 1));
    }

    public function testObjectsDependOnTheOneTheNewVersionNames(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE], versioned: true, erasable: true);
        $this->define('partner', [self::TITLE], versioned: true, erasable: true);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'unit', $number, '{}');
            $this->write($this->connection, 'partner', $number, '{}');
        }

        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true];
        $partner = ['name' => 'partner', 'kind' => 'reference', 'to' => 'partner'];
        $this->define('contract', [$unit, ['required' => true] + $partner], versioned: true, erasable: true);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'contract', $number, \sprintf('{"unit":"%s","partner":"%s"}', self::id($number), self::id(3 - $number)));
        }

        $id = new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['on_delete' => 'refuse'] + $unit, ['on_delete' => 'cascade', 'required' => true] + $partner]), 'versioned' => true, 'erasable' => true], [['cast' => ['field' => 'unit']], ['cast' => ['field' => 'partner']]]);

        // WHEN
        new Migrator($this->connection)->run();

        // THEN
        self::assertSame(MigrationState::Switched, new Migrator($this->connection)->find('contract', $id)->state);

        // WHEN
        $this->delete($this->connection, 'partner', 2);

        // THEN
        self::assertSame([null, \sprintf('{"unit":"%s","partner":"%s"}', self::id(2), self::id(1))], [$this->contentOf('contract', 1), $this->contentOf('contract', 2)]);

        // WHEN
        new Migrator($this->connection, new MockClock('2027-02-01'))->run();
        $this->delete($this->connection, 'partner', 2, erase: true);

        // THEN
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(DISTINCT object_id) FROM data_contract_revisions WHERE content IS NOT NULL'));
        $this->expectException(ObjectReferenced::class);
        $this->delete($this->connection, 'unit', 2);
    }

    /** Only the registry says what a deleted object depended on, and in the column of the new version. */
    public function testWhatDependedOnAnErasedObjectIsErasedAcrossAMigration(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE], versioned: true, erasable: true);
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true];
        $this->define('contract', [self::TITLE, $unit], versioned: true, erasable: true);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'unit', $number, '{}');
            $this->write($this->connection, 'contract', $number, \sprintf('{"title":"a","unit":"%s"}', self::id($number)));
        }

        $this->delete($this->connection, 'unit', 1);
        new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => 'name', 'kind' => 'text', 'max_length' => 50], $unit]), 'versioned' => true, 'erasable' => true], [['rename' => ['from' => 'title', 'to' => 'name']]]);
        new Migrator($this->connection)->run();
        new Migrator($this->connection, new MockClock('2027-02-01'))->run();

        // WHEN
        $this->delete($this->connection, 'unit', 1, erase: true);

        // THEN
        self::assertSame([self::id(2)], $this->connection->fetchFirstColumn('SELECT DISTINCT object_id FROM data_contract_revisions WHERE content IS NOT NULL'));
    }

    /** The version that deleted them is the last one that knows a field for their owner. */
    public function testWhatDependedOnAnErasedObjectIsErasedWhenItsTypeDependsOnNothingAnyMore(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE], versioned: true, erasable: true);
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'];
        $this->define('contract', [['on_delete' => 'cascade', 'required' => true] + $unit], versioned: true, erasable: true);
        $contract = ['name' => 'contract', 'kind' => 'reference', 'to' => 'contract', 'on_delete' => 'cascade', 'required' => true];
        $this->define('contract_note', [self::TITLE, $contract], versioned: true, erasable: true);

        foreach ([1 => 1, 2 => 2, 3 => 1] as $number => $owner) {
            $this->write($this->connection, 'unit', $number, '{}');
            $this->write($this->connection, 'contract', $number, \sprintf('{"unit":"%s"}', self::id($owner)));
            $this->write($this->connection, 'contract_note', $number, \sprintf('{"title":"a","contract":"%s"}', self::id($number)));
        }

        $this->delete($this->connection, 'unit', 1);

        foreach ([['on_delete' => 'refuse', 'required' => true], ['on_delete' => 'clear']] as $change) {
            $this->startOf($change + $unit, [['cast' => ['field' => 'unit']]]);
            new Migrator($this->connection)->run();
        }

        new Migrator($this->connection, new MockClock('2027-02-01'))->run();
        // One that came back depends on nobody, also when it is deleted again.
        $this->restore('unit', 1, 1, 'anna', '15:00:00');
        $this->restore('contract', 3, 1, 'anna', '15:00:00');
        $this->delete($this->connection, 'contract', 3);

        // WHEN
        $this->delete($this->connection, 'unit', 1, erase: true);

        // THEN
        $left = fn(string $type): array => array_map(static fn(mixed $id): int => (int) substr(\is_string($id) ? $id : '', -12), $this->connection->fetchFirstColumn(\sprintf('SELECT DISTINCT object_id FROM data_%s_revisions WHERE content IS NOT NULL ORDER BY object_id', $type)));
        self::assertSame([[2, 3], [2, 3]], [$left('contract'), $left('contract_note')]);
        self::assertSame('{"unit":"' . self::id(2) . '"}', $this->contentOf('contract', 2));
    }

    /** An object without revisions has nothing to erase itself, and still stands between two that have them. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnErasureGoesOnThroughATypeThatHadNoRevisions(bool $versionedNow): void
    {
        // GIVEN
        $owner = static fn(string $type): array => ['name' => $type, 'kind' => 'reference', 'to' => $type, 'on_delete' => 'cascade', 'required' => true];
        $this->define('unit', [self::TITLE], versioned: true, erasable: true);
        $this->define('contract', [$owner('unit')], erasable: true);
        $this->define('contract_note', [self::TITLE, $owner('contract')], versioned: true, erasable: true);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'unit', $number, '{}');
            $this->write($this->connection, 'contract', $number, \sprintf('{"unit":"%s"}', self::id($number)));
            $this->write($this->connection, 'contract_note', $number, \sprintf('{"title":"a","contract":"%s"}', self::id($number)));
        }

        $this->delete($this->connection, 'unit', 1);
        new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described(['on_delete' => 'refuse'] + $owner('unit'))], 'versioned' => $versionedNow, 'erasable' => true], [['cast' => ['field' => 'unit']]]);
        new Migrator($this->connection)->run();
        new Migrator($this->connection, new MockClock('2027-02-01'))->run();

        // WHEN
        $this->delete($this->connection, 'unit', 1, erase: true);

        // THEN
        self::assertSame([self::id(2)], $this->connection->fetchFirstColumn('SELECT DISTINCT object_id FROM data_contract_note_revisions WHERE content IS NOT NULL'));
        self::assertEquals(0, $this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_owners'));
    }

    /** Abandoned or not, a migration does not make an object depend on what it did not depend on at its last deletion. */
    public function testAnOwnerFromBeforeAnAbandonedMigrationIsNoOwnerAnyMore(): void
    {
        // GIVEN
        $this->define('unit', [self::TITLE], versioned: true, erasable: true);
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'required' => true];
        $this->define('contract', [['on_delete' => 'cascade'] + $unit], versioned: true, erasable: true);
        $this->write($this->connection, 'unit', 1, '{}');
        $this->write($this->connection, 'unit', 2, '{}');
        $this->write($this->connection, 'contract', 1, \sprintf('{"unit":"%s"}', self::id(1)));
        $this->delete($this->connection, 'contract', 1);
        $migrator = new Migrator($this->connection);
        $start = fn(): MigrationId => $this->startOf(['on_delete' => 'refuse'] + $unit, [['cast' => ['field' => 'unit']]]);
        $id = $start();

        foreach ($migrator->steps() as $progress) {
            if ($progress->migration->state === MigrationState::Completing) {
                break;
            }
        }

        $migrator->abandon('contract', $id);
        $this->restore('contract', 1, 1, 'anna', '15:00:00');
        $this->write($this->connection, 'contract', 1, \sprintf('{"unit":"%s"}', self::id(2)));
        $this->delete($this->connection, 'contract', 1);
        $content = fn(): mixed => $this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_revisions WHERE content IS NOT NULL');

        // WHEN
        $start();
        $migrator->run();
        $this->delete($this->connection, 'unit', 1, erase: true);

        // THEN
        self::assertEquals(3, $content());

        // WHEN
        $this->delete($this->connection, 'unit', 2, erase: true);

        // THEN
        self::assertEquals(0, $content());
    }

    /** Of every version, also when it was deleted before the switch. */
    public function testNothingIsLeftOfAnErasedObjectInTheFormerTables(): void
    {
        // GIVEN
        $place = ['name' => 'place', 'kind' => 'structure', 'fields' => [self::described(['name' => 'town', 'kind' => 'text'])]];
        $tags = ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20]];
        $this->define('contract', [self::TITLE, $place, $tags], versioned: true, erasable: true);
        $this->define('contract_note', [self::TITLE], erasable: true);
        $this->write($this->connection, 'contract_note', 1, '{"title":"kept"}');

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'contract', $number, '{"title":"secret","place":{"town":"secret"},"tags":["secret"]}');
        }

        $migrator = new Migrator($this->connection);

        foreach (['name', 'label'] as $step => $name) {
            $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['name' => $name, 'kind' => 'text', 'max_length' => 50], $place, $tags]), 'versioned' => true, 'erasable' => true], [['rename' => ['from' => ['title', 'name'][$step], 'to' => $name]]]);
            $migrator->run();
        }

        // One that does not pass is named beside its findings.
        $blocked = $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), [['kind' => 'integer'] + ['name' => 'label'], $place, $tags]), 'versioned' => true, 'erasable' => true], [['cast' => ['field' => 'label']]]);
        $migrator->run();

        try {
            $this->delete($this->connection, 'contract', 1, erase: true);
            self::fail('Its type is being migrated.');
        } catch (TypeIsMigrating) {
        }

        $migrator->abandon('contract', $blocked);

        $left = function (): array {
            $left = [];

            foreach (['v1', 'v1_place', 'v1_tags', 'v2', 'v2_place', 'v2_tags', 'v3', 'v3_place', 'v3_tags', 'rejected'] as $table) {
                $key = match (true) {
                    $table === 'rejected' => 'object_id',
                    str_contains($table, '_') => 'parent_id',
                    default => 'id',
                };
                $left[$table] = array_map(static fn(mixed $id): int => (int) substr(\is_string($id) ? $id : '', -12), $this->connection->fetchFirstColumn(\sprintf('SELECT %1$s FROM data_contract_%2$s ORDER BY %1$s', $key, $table)));
            }

            return $left;
        };

        // WHEN
        $this->delete($this->connection, 'contract', 2);

        // THEN
        self::assertSame(array_fill_keys(['v1', 'v1_place', 'v1_tags', 'v2', 'v2_place', 'v2_tags'], [1, 2, 3]) + array_fill_keys(['v3', 'v3_place', 'v3_tags'], [1, 3]) + ['rejected' => [1, 2, 3]], $left());

        // WHEN
        $this->delete($this->connection, 'contract', 1, erase: true);
        $this->delete($this->connection, 'contract', 2, erase: true);

        // THEN
        self::assertEquals(array_fill_keys(array_keys($left()), [3]), $left());
        self::assertSame('{"title":"kept"}', $this->contentOf('contract_note', 1));
    }

    public function testRevisionsBeginWithTheVersionThatKeepsThem(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}', 'anna');
        $this->write($this->connection, 'contract', 1, '{"title":"b"}', 'jan', '13:00:00');
        $this->write($this->connection, 'contract', 2, '{"title":"c"}');
        $this->delete($this->connection, 'contract', 2);
        $this->start(['name' => 'name', 'kind' => 'text', 'max_length' => 50], [['rename' => ['from' => 'title', 'to' => 'name']]], true);

        // WHEN
        new Migrator($this->connection)->run();
        $this->write($this->connection, 'contract', 1, '{"name":"d"}');

        // THEN
        self::assertEquals(
            [[self::id(1), 2, 2, '{"name":"b"}', 'jan'], [self::id(1), 3, 2, '{"name":"d"}', 'somebody'], [self::id(2), 2, 2, null, 'jan']],
            $this->connection->fetchAllNumeric('SELECT object_id, rev, type_major, content, created_by FROM data_contract_revisions ORDER BY object_id, rev'),
        );
        self::assertSame(4, $this->restore('contract', 1, 2, 'anna', '15:00:00'));
        self::assertSame('{"name":"b"}', $this->contentOf('contract', 1));
    }

    public function testTheAuditBeginsWithTheVersionThatKeepsIt(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE]);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}');
        new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described(['name' => 'name', 'kind' => 'text', 'max_length' => 50])], 'audited' => true], [['rename' => ['from' => 'title', 'to' => 'name']]]);

        // WHEN
        new Migrator($this->connection)->run();
        $this->write($this->connection, 'contract', 1, '{"name":"b"}', 'anna');
        $entries = iterator_to_array(new DbalAuditReader($this->connection, new ObjectQueryCompiler($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()))->list(VisibleType::everything($this->type('contract')), new ObjectId(self::id(1)), new PageSize(10), null), false);

        // THEN
        self::assertSame([[2, 'anna']], array_map(static fn(AuditEntry $one): array => [$one->revision->value, $one->authorship->by->value], $entries));
    }

    public function testARevisionIsReadAsItWasWrittenAndRestoredOnlyWhenItFits(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE, ['name' => 'size', 'kind' => 'integer']], versioned: true);
        $this->write($this->connection, 'contract', 1, '{"title":"a","size":3}');
        $this->write($this->connection, 'contract', 1, '{"size":4}');
        $this->start(['name' => 'size', 'kind' => 'integer'], [['remove' => ['field' => 'title']]], true);

        // WHEN
        new Migrator($this->connection)->run();

        // THEN
        self::assertEquals([1, 1], $this->connection->fetchFirstColumn('SELECT type_major FROM data_contract_revisions ORDER BY rev'));
        self::assertSame(2, $this->restore('contract', 1, 2, 'anna', '15:00:00'));
        $this->expectException(RevisionNotRestorable::class);
        $this->expectExceptionMessage('Revision 1 cannot be restored: its content cannot be written as it is. Read it, change what is named here, and write it as the content of the object.');
        $this->restore('contract', 1, 1, 'anna', '15:00:00');
    }

    /** What a former migration made of it is not of the present version either. */
    public function testWhatWasWrittenIsRestoredWhenItFitsAgain(): void
    {
        // GIVEN
        $title = ['name' => 'title', 'kind' => 'text', 'max_length' => 50];
        $this->define('contract', [self::TITLE], versioned: true);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}');
        $this->start(['name' => 'name'] + $title, [['rename' => ['from' => 'title', 'to' => 'name']]], true);
        new Migrator($this->connection)->run();
        $this->write($this->connection, 'contract', 1, '{"name":"b"}');

        // WHEN
        $this->start($title, [['rename' => ['from' => 'name', 'to' => 'title']]], true);
        new Migrator($this->connection)->run();

        // THEN
        self::assertSame(3, $this->restore('contract', 1, 1, 'anna', '15:00:00'));
        self::assertSame('{"title":"a"}', $this->contentOf('contract', 1));
    }

    public function testADeletedObjectComesBackWithoutAFieldThatCameAndWent(): void
    {
        // GIVEN
        $title = ['name' => 'title', 'kind' => 'text', 'max_length' => 50];
        $this->define('contract', [self::TITLE], versioned: true);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}');
        $with = ['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described($title), self::described(['name' => 'size', 'kind' => 'text'])], 'versioned' => true];
        new Migrator($this->connection)->start($with, [['set' => ['field' => 'size', 'value' => 'old.title']]]);
        new Migrator($this->connection)->run();
        $this->delete($this->connection, 'contract', 1);

        // WHEN
        $this->start($title, [['remove' => ['field' => 'size']]], true);
        new Migrator($this->connection)->run();

        // THEN
        self::assertSame(3, $this->restore('contract', 1, 1, 'anna', '15:00:00'));
        self::assertSame('{"title":"a"}', $this->contentOf('contract', 1));
    }

    /** Neither is of the present version, and only one of them fits it. */
    public function testWhatAFormerMigrationMadeIsRestoredWhenWhatWasWrittenDoesNotFit(): void
    {
        // GIVEN
        $name = ['name' => 'name', 'kind' => 'text', 'max_length' => 50];
        $this->define('contract', [self::TITLE], versioned: true);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}');
        $this->start($name, [['rename' => ['from' => 'title', 'to' => 'name']]], true);
        new Migrator($this->connection)->run();
        $this->write($this->connection, 'contract', 1, '{"name":"b"}');

        // WHEN
        $this->start(['max_length' => 40] + $name, [['cast' => ['field' => 'name']]], true);
        new Migrator($this->connection)->run();

        // THEN
        self::assertSame(3, $this->restore('contract', 1, 1, 'anna', '15:00:00'));
        self::assertSame('{"name":"a"}', $this->contentOf('contract', 1));
    }

    /**
     * The first revision has only what was written, and the second also what the first migration made of it.
     *
     * @param array{list<string>, list<array<string, array<string, string>>>} $first the texts after a migration, and its steps
     * @param array{list<string>, list<array<string, array<string, string>>>} $second of the one that follows when the object is deleted
     * @param list<string> $findings of the first revision
     * @param string|null $restored the second revision, null when it is refused with the same findings
     */
    #[DataProvider('namesUsedAgain')]
    public function testNoValueIsRestoredUnderTheNameOfAnotherField(array $first, array $second, array $findings, ?string $restored): void
    {
        // GIVEN
        $this->define('contract', self::texts('title', 'label'), versioned: true);
        $this->write($this->connection, 'contract', 1, '{"title":"a","label":"b"}');
        $this->write($this->connection, 'contract', 1, '{"title":"c","label":"d"}');
        $this->migrateTexts(...$first);
        $this->delete($this->connection, 'contract', 1);
        $this->migrateTexts(...$second);

        // THEN
        self::assertSame($findings, $this->refusedToRestore(1));

        if ($restored === null) {
            self::assertSame($findings, $this->refusedToRestore(2));
        } else {
            self::assertSame(4, $this->restore('contract', 1, 2, 'anna', '15:00:00'));
            self::assertSame($restored, $this->contentOf('contract', 1));
        }
    }

    /** @return iterable<string, array{array{list<string>, list<array<string, array<string, string>>>}, array{list<string>, list<array<string, array<string, string>>>}, list<string>, string|null}> */
    public static function namesUsedAgain(): iterable
    {
        $swap = [['rename' => ['from' => 'title', 'to' => 'label']], ['rename' => ['from' => 'label', 'to' => 'title']]];
        $note = [['set' => ['field' => 'note', 'value' => "'x'"]]];
        $both = ['/title object.other_field', '/label object.other_field'];

        yield 'swapped, and changed once more' => [[['title', 'label'], $swap], [['title', 'label', 'note'], $note], $both, '{"title":"d","label":"c"}'];
        yield 'changed, and then swapped' => [[['title', 'label', 'note'], $note], [['title', 'label', 'note'], $swap], $both, null];
        yield 'removed and added again' => [[['label'], [['remove' => ['field' => 'title']]]], [['title', 'label'], [['set' => ['field' => 'title', 'value' => "'x'"]]]], ['/title object.other_field'], '{"label":"d"}'];
        yield 'renamed, and the name given to another' => [
            [['title', 'name'], [['rename' => ['from' => 'label', 'to' => 'name']]]],
            [['title', 'name', 'label'], [['set' => ['field' => 'label', 'value' => "'x'"]]]],
            ['/label object.other_field'],
            '{"title":"c","name":"d"}',
        ];
    }

    /** In a list each entry is named, and what is not a field any more is said in the same answer. */
    public function testEveryValueUnderAnotherNameIsNamed(): void
    {
        // GIVEN
        $part = static fn(string $kind, string ...$names): array => ['fields' => array_map(static fn(string $name): array => self::described(['name' => $name, 'kind' => $kind]), array_values($names))];
        $fields = static fn(string $place, string ...$parts): array => [
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure'] + $part('integer', 'a', 'b')],
            ['name' => $place, 'kind' => 'structure'] + $part('text', ...$parts),
        ];
        $this->define('contract', [...$fields('place', 'town', 'street'), ['name' => 'gone', 'kind' => 'text']], versioned: true);
        $this->write($this->connection, 'contract', 1, '{"items":[{"a":1},{"a":2,"b":3}],"place":{"town":"x","street":"y"},"gone":"z"}');
        $this->write($this->connection, 'contract', 1, '{}');
        new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => array_map(self::described(...), $fields('place', 'town', 'street')), 'versioned' => true], [
            ['rename' => ['from' => 'items.a', 'to' => 'items.b']],
            ['rename' => ['from' => 'items.b', 'to' => 'items.a']],
            ['rename' => ['from' => 'place.town', 'to' => 'place.street']],
            ['rename' => ['from' => 'place.street', 'to' => 'place.town']],
            ['remove' => ['field' => 'gone']],
        ]);

        // WHEN
        new Migrator($this->connection)->run();

        // THEN
        self::assertEqualsCanonicalizing([
            '/items/0/a object.other_field',
            '/items/1/a object.other_field',
            '/items/1/b object.other_field',
            '/place/town object.other_field',
            '/place/street object.other_field',
            '/gone object.unknown_field',
        ], $this->refusedToRestore(1));
    }

    /**
     * @param list<string> $names of the fields afterwards
     * @param list<array<string, array<string, string>>> $steps
     */
    private function migrateTexts(array $names, array $steps): void
    {
        new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => self::texts(...$names), 'versioned' => true], $steps);
        new Migrator($this->connection)->run();
    }

    /** @return list<array<string, mixed>> */
    private static function texts(string ...$names): array
    {
        return array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'text', 'max_length' => 50, 'classification' => 'public', 'description' => 'A field.'], array_values($names));
    }

    /** @return list<string> why */
    private function refusedToRestore(int $revision): array
    {
        try {
            $this->restore('contract', 1, $revision, 'anna', '15:00:00');
        } catch (RevisionNotRestorable $refusal) {
            return array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $refusal->findings->errors);
        }

        self::fail('It was restored as ' . $this->contentOf('contract', 1));
    }

    /** What the migration made of an object is in no revision until somebody changes the object. */
    public function testWhatAMigrationMadeOfAnObjectCanBeBroughtBack(): void
    {
        // GIVEN
        $this->define('contract', [self::TITLE], versioned: true, erasable: true);

        foreach ([1 => '{"title":"a"}', 2 => '{"title":"b"}', 3 => '{"title":"c"}', 4 => '{"title":"d"}'] as $number => $content) {
            $this->write($this->connection, 'contract', $number, $content);
        }

        $this->delete($this->connection, 'contract', 4);
        $this->startOf(['name' => 'name', 'kind' => 'text', 'max_length' => 50], [['rename' => ['from' => 'title', 'to' => 'name']]]);
        new Migrator($this->connection)->run();
        $kept = fn(): array => $this->connection->fetchAllNumeric('SELECT object_id, rev, type_major, content FROM data_contract_migrated ORDER BY object_id, rev');

        // THEN
        self::assertSame([], $kept());
        self::assertSame(1, $this->restore('contract', 1, 1, 'anna', '15:00:00'));

        // WHEN
        $this->delete($this->connection, 'contract', 1);
        $this->write($this->connection, 'contract', 2, '{"name":"new"}');
        $this->write($this->connection, 'contract', 2, '{"name":"newer"}');
        $restored = [$this->restore('contract', 1, 1, 'anna', '15:00:00'), $this->restore('contract', 2, 1, 'anna', '15:00:00')];

        // THEN
        self::assertEquals([3, 4], $restored);
        self::assertSame(['{"name":"a"}', '{"name":"b"}', '{"name":"c"}'], array_map(fn(int $number): ?string => $this->contentOf('contract', $number), [1, 2, 3]));
        self::assertEquals([[self::id(1), 1, 2, '{"name":"a"}'], [self::id(2), 1, 2, '{"name":"b"}']], $kept());
        self::assertEquals([[1, '{"title":"a"}'], [2, null], [3, '{"name":"a"}']], $this->connection->fetchAllNumeric('SELECT rev, content FROM data_contract_revisions WHERE object_id = ? ORDER BY rev', [self::id(1)]));

        // WHEN
        $this->delete($this->connection, 'contract', 1, erase: true);
        $this->startOf(['name' => 'label', 'kind' => 'text', 'max_length' => 50], [['rename' => ['from' => 'name', 'to' => 'label']]]);
        new Migrator($this->connection)->run();
        $this->delete($this->connection, 'contract', 3);

        // THEN
        self::assertEquals([[self::id(2), 1, 2, '{"name":"b"}'], [self::id(3), 1, 3, '{"label":"c"}']], $kept());
        self::assertSame(3, $this->restore('contract', 3, 1, 'anna', '15:00:00'));
        $this->expectException(RevisionNotRestorable::class);
        $this->restore('contract', 2, 1, 'anna', '15:00:00');
    }

    /**
     * @param array<string, mixed> $field
     * @param list<array<string, array<string, string>>> $steps
     */
    private function startOf(array $field, array $steps): MigrationId
    {
        return new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described($field)], 'versioned' => true, 'erasable' => true], $steps);
    }

    /**
     * @param array<string, mixed> $field
     * @param list<array<string, array<string, string>>> $steps
     */
    private function start(array $field, array $steps, bool $versioned = false): MigrationId
    {
        return new Migrator($this->connection)->start(['name' => 'contract', 'description' => 'A type.', 'fields' => [self::described($field)], 'versioned' => $versioned], $steps);
    }

    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }
}
