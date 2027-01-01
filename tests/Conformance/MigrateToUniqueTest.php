<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\ValueTaken;
use App\Domain\Migrations\MigrationState;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class MigrateToUniqueTest extends ObjectsConformanceTestCase
{
    private const array FIELDS = [
        ['name' => 'number', 'kind' => 'text', 'max_length' => 40, 'filterable' => true],
        ['name' => 'part', 'kind' => 'text', 'max_length' => 40],
        ['name' => 'year', 'kind' => 'text', 'max_length' => 40],
    ];

    /** The steps make one number of two fields. */
    private const array NEW = [
        ['name' => 'whole', 'kind' => 'text', 'max_length' => 40, 'filterable' => true],
        ['name' => 'year', 'kind' => 'integer', 'filterable' => true],
    ];

    private const array STEPS = [
        ['set' => ['field' => 'whole', 'value' => "old.number ~ old.part"]],
        ['remove' => ['field' => 'number']],
        ['remove' => ['field' => 'part']],
        ['cast' => ['field' => 'year']],
    ];

    private Migrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrator = new Migrator($this->connection);
    }

    public function testObjectsThatShareAValueOnlyAfterTheStepsAreAmongTheFailedOnes(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, versioned: true, unique: [['number']]);

        foreach (['A/1|2026', 'A/|2025', 'B/1|no year', 'B/2|1999', 'C/1|1998', 'C|1997', 'D|1999', 'E|1999'] as $index => $written) {
            [$number, $year] = explode('|', $written);
            $this->store($index + 1, ['number' => $number, 'part' => match ($index) {
                1 => '1', 5 => '/1', default => ''
            }, 'year' => $year]);
        }

        $this->store(20, ['number' => 'F', 'part' => 'F']);
        $this->store(21, ['number' => 'FF', 'part' => '']);
        $this->store(22, []);
        $this->store(23, ['part' => 'F']);

        // WHEN
        $id = $this->migrator->start(self::definition([['whole'], ['year']]), self::STEPS);
        $this->migrator->run();
        $blocked = $this->migrator->find('contract', $id);

        // THEN
        self::assertSame([MigrationState::Blocked, 12, 2, 10], [$blocked->state, $blocked->total, $blocked->copied, $blocked->failed]);
        self::assertSame([
            1 => ['/whole object.value_taken'],
            2 => ['/whole object.value_taken'],
            3 => ['/year mapping.type'],
            4 => ['/year object.value_taken'],
            5 => ['/whole object.value_taken'],
            6 => ['/whole object.value_taken'],
            7 => ['/year object.value_taken'],
            8 => ['/year object.value_taken'],
            20 => ['/whole object.value_taken'],
            21 => ['/whole object.value_taken'],
        ], $this->migrator->failures('contract', $id));
        self::assertSame(['contract ' . $id->value], $this->blocked());

        // WHEN
        $this->migrator->abandon('contract', $id);

        // THEN
        self::assertTrue($this->store(30, ['number' => 'new']));
        self::assertTrue($this->isTaken(['number' => 'FF']));
    }

    /** They are words that the search for shared values needs itself. */
    public function testFieldsOfAnyNameCanBeUnique(): void
    {
        // GIVEN
        $names = ['one', 'other', 'objects', 'g', 'd', 'g0', 'o0', 's'];
        $fields = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true], $names);
        $this->define('contract', [...$fields, ['name' => 'gone', 'kind' => 'integer']]);
        $this->store(1, array_fill_keys($names, 1));
        $this->store(2, array_fill_keys($names, 1));
        $definition = ['name' => 'contract', 'description' => 'A contract.', 'fields' => array_map(self::described(...), $fields), 'unique' => array_map(static fn(string $name): array => [$name], $names)];

        // WHEN
        $id = $this->migrator->start($definition, [['remove' => ['field' => 'gone']]]);
        $this->migrator->run();

        // THEN
        $codes = array_map(static fn(string $name): string => \sprintf('/%s object.value_taken', $name), $names);
        self::assertSame([1 => $codes, 2 => $codes], $this->migrator->failures('contract', $id));
    }

    public function testBothVersionsHaveAnIndexOfTheirOwn(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, versioned: true, unique: [['number']]);
        $this->store(1, ['number' => 'A', 'part' => '1', 'year' => '2026']);
        $this->store(2, ['number' => 'B', 'part' => '1', 'year' => '2026']);

        // WHEN
        $id = $this->migrator->start(self::definition([['whole'], ['whole', 'year']]), self::STEPS);
        $this->migrator->run();

        // THEN
        self::assertSame(MigrationState::Switched, $this->migrator->find('contract', $id)->state);
        self::assertSame([['id', 'number', 'number,id'], ['id', 'whole', 'whole,id', 'whole,year', 'year,id']], [$this->tables('contract')['data_v1'][1], $this->tables('contract')['data_v2'][1]]);
        self::assertTrue($this->isTaken(['whole' => 'A1']));
        self::assertTrue($this->store(3, ['whole' => 'A']));

        // WHEN
        $this->delete($this->connection, 'contract', 1);
        $this->store(4, ['whole' => 'A1']);

        // THEN
        try {
            $this->restore('contract', 1, 1, 'anna', '15:00:00');
            self::fail('It was restored.');
        } catch (ValueTaken $refusal) {
            self::assertCount(1, $refusal->values);
        }
    }

    public function testFieldsStopBeingUnique(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS, unique: [['number']]);
        $this->store(1, ['number' => 'A', 'part' => '1']);
        $this->store(2, ['number' => 'A1', 'part' => '']);

        // WHEN
        $id = $this->migrator->start(self::definition([]), self::STEPS);
        $this->migrator->run();

        // THEN
        self::assertSame(MigrationState::Switched, $this->migrator->find('contract', $id)->state);
        self::assertSame($this->contentOf('contract', 1), $this->contentOf('contract', 2));
    }

    /** What was found is kept with what is still to look for, so nothing is listed twice. */
    public function testItGoesOnAfterAnInterruption(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);

        foreach (range(1, 7) as $number) {
            $this->store($number, ['number' => 'same', 'part' => '']);
        }

        $id = $this->migrator->start(self::definition([['whole']]), self::STEPS);

        // WHEN
        for ($runs = 0; $this->migrator->find('contract', $id)->state !== MigrationState::Blocked && $runs < 20; ++$runs) {
            foreach ($this->migrator->steps() as $progress) {
                self::assertNull($progress->failure);

                break;
            }
        }

        // THEN
        $blocked = $this->migrator->find('contract', $id);
        self::assertSame([MigrationState::Blocked, 0, 7], [$blocked->state, $blocked->copied, $blocked->failed]);
        self::assertSame(range(1, 7), array_keys($this->migrator->failures('contract', $id)));
    }

    /** Only the first portion looks at all objects, and a portion that was not recorded is not lost. */
    public function testSharedValuesAreLookedForOnceWhateverBreaksOff(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);

        foreach (range(1, 9) as $number) {
            $this->store($number, ['number' => 'same', 'part' => '']);
        }

        $breaking = DriverManager::getConnection(['wrapperClass' => BreakingConnection::class] + $this->connection->getParams());
        $breaking->failure = new \Error('Interrupted.');
        $migrator = new Migrator($breaking);
        $id = $migrator->start(self::definition([['whole']]), self::STEPS);

        // WHEN
        $runs = 0;

        while ($this->migrator->find('contract', $id)->state !== MigrationState::Blocked && $runs < 50) {
            $breaking->statementsLeft = $runs++;

            try {
                $migrator->run();
            } catch (\Error $error) {
                self::assertSame('Interrupted.', $error->getMessage());
            }
        }

        // THEN
        $breaking->close();
        $blocked = $this->migrator->find('contract', $id);
        self::assertSame([MigrationState::Blocked, 0, 9], [$blocked->state, $blocked->copied, $blocked->failed]);
        self::assertSame(range(1, 9), array_keys($this->migrator->failures('contract', $id)));
        self::assertGreaterThan(5, $runs);
    }

    public function testSharedValuesAreLookedForAgainWhenTheConnectionWasLost(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);

        foreach (range(1, 9) as $number) {
            $this->store($number, ['number' => 'same', 'part' => '']);
        }

        $own = $this->otherConnection();
        $migrator = new Migrator($own);
        $id = $migrator->start(self::definition([['whole']]), self::STEPS);
        $platform = $this->connection->getDatabasePlatform();

        foreach ($migrator->steps() as $progress) {
            if ($progress->migration->failed > 0) {
                break;
            }
        }

        unset($progress);
        $recorded = $this->migrator->find('contract', $id)->failed;

        if ($platform instanceof SQLitePlatform) {
            $own->close();
        } else {
            $isPostgres = $platform instanceof PostgreSQLPlatform;
            /** @var int|numeric-string $process */
            $process = $own->fetchOne($isPostgres ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()');
            $this->connection->executeStatement(\sprintf($isPostgres ? 'SELECT pg_terminate_backend(%d)' : 'KILL %d', $process));

            try {
                $migrator->run();
                self::fail('The connection is there.');
            } catch (DriverException) {
            }
        }

        // WHEN
        $migrator->run();

        // THEN
        $blocked = $this->migrator->find('contract', $id);
        self::assertGreaterThan(0, $recorded);
        self::assertLessThan(9, $recorded);
        self::assertSame([MigrationState::Blocked, 0, 9], [$blocked->state, $blocked->copied, $blocked->failed]);
        self::assertSame(range(1, 9), array_keys($this->migrator->failures('contract', $id)));
    }

    /** @param array<string, string|int> $content */
    private function store(int $number, array $content): bool
    {
        return $this->write($this->connection, 'contract', $number, json_encode((object) $content, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, string|int> $content */
    private function isTaken(array $content): bool
    {
        try {
            $this->store(99, $content);

            return false;
        } catch (ValueTaken) {
            return true;
        }
    }

    /**
     * @param list<list<string>> $unique
     *
     * @return array<string, mixed>
     */
    private static function definition(array $unique): array
    {
        return ['name' => 'contract', 'description' => 'A contract.', 'versioned' => $unique !== [] && \count($unique) > 1, 'fields' => array_map(self::described(...), self::NEW), 'unique' => $unique];
    }
}
