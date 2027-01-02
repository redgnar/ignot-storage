<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\ListTallies;
use App\Application\Diagnostics\ListTally;
use App\Application\Diagnostics\Shape\ListShape;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeId;
use App\Infrastructure\Diagnostics\DbalListStatistics;
use App\Infrastructure\Metrics\MeasuredObjectReader;
use App\Infrastructure\Persistence\DbalObjectReader;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Tests\Application\Diagnostics\CountedLists;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Component\Process\Process;

/** What workers count together, on every database. */
final class ListStatisticsTest extends ObjectsConformanceTestCase
{
    public function testWorkersAddToTheSameRowsWithoutLosingAny(): void
    {
        // GIVEN
        $adding = array_map(static fn(int $number): Process => new Process(['php', '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $connection = Doctrine\DBAL\DriverManager::getConnection((new Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse($argv[1]));
            $statistics = new App\Infrastructure\Diagnostics\DbalListStatistics($connection);
            $lists = new App\Tests\Application\Diagnostics\CountedLists();
            $written = 0;
            for ($i = 0; $i < 40; ++$i) {
                $tallies = array_map(fn(int $n) => App\Application\Diagnostics\ListTally::one($lists->type->id, $lists->type->version->major, App\Application\Diagnostics\Shape\ListShape::of($lists->query("n$n == 1")), 100 * $argv[2], new DateTimeImmutable()), range(1, 28));
                shuffle($tallies);
                $written += $statistics->add(new App\Application\Diagnostics\ListTallies(...$tallies), new App\Application\Diagnostics\ListTallies()) ? 1 : 0;
            }
            echo $written;
            PHP, (string) getenv('DATABASE_URL'), (string) $number], timeout: 120), range(1, 4));

        // WHEN
        array_walk($adding, static fn(Process $one) => $one->start());
        array_walk($adding, static fn(Process $one) => $one->wait());

        // THEN
        $written = array_map(static fn(Process $one): int => (int) $one->getOutput(), $adding);
        self::assertSame('', implode(array_map(static fn(Process $one): string => $one->getErrorOutput(), $adding)));
        self::assertGreaterThan(100, array_sum($written), 'Nearly all of them got their turn at once.');
        $rows = $this->rows();
        self::assertCount(28, $rows);

        foreach ($rows as $row) {
            self::assertEquals([array_sum($written), $written[0] * 100 + $written[1] * 200 + $written[2] * 300 + $written[3] * 400, 400], [$row['calls'], $row['total'], $row['longest']]);
        }
    }

    public function testARowTellsWhenItWasUsedAndHowLongItTypicallyTakes(): void
    {
        // GIVEN
        $statistics = new DbalListStatistics($this->connection);
        $gone = fn(string $at, ?TypeId $type = null): ListTallies => new ListTallies($this->tally('n1 == 1', at: $at, type: $type));
        $other = new TypeId('0195c1a2-7b3e-7f10-9c44-0000000000ff');

        // WHEN
        foreach (['2027-01-02 10:00:00' => 1_000, '2027-01-03 10:00:00' => 4_000, '2027-01-01 10:00:00' => 2_000] as $at => $time) {
            self::assertTrue($statistics->add(new ListTallies($this->tally('unit == "a"', $time, $at)), match ($time) {
                1_000 => new ListTallies(),
                4_000 => $gone('2027-01-03 09:00:00'),
                2_000 => $gone('2027-01-04 10:00:00', $other),
            }));
        }

        // THEN
        [$row] = $this->rows();
        self::assertEquals([3, 7_000, 4_000], [$row['calls'], $row['total'], $row['longest']]);
        self::assertEqualsWithDelta(2_000, exp((float) $row['logarithms'] / 3), 1);
        self::assertSame(['2027-01-02 10:00:00', '2027-01-03 10:00:00'], [$row['first_at'], $row['last_at']]);
        self::assertSame([['2027-01-02 10:00:00', '2027-01-03 09:00:00'], ['2027-01-04 10:00:00', '2027-01-04 10:00:00']], $this->connection->fetchAllNumeric('SELECT since, left_out_at FROM list_counts ORDER BY since'));
    }

    public function testAFrequentShapeStaysHoweverManyOddOnesThereAre(): void
    {
        // GIVEN
        $type = $this->define('contract', [['name' => 'unit', 'kind' => 'integer', 'filterable' => true]]);
        $statistics = new DbalListStatistics($this->connection);
        $odd = [];

        for ($one = 1; $one <= 28; ++$one) {
            for ($other = $one + 1; $other <= 28; ++$other) {
                $odd[] = $this->tally(\sprintf('n%d == 1 and n%d == 2', $one, $other), type: $type->id);
            }
        }

        // WHEN
        foreach (array_chunk($odd, 60) as $number => $some) {
            // It begins when there are as many as there can be, each of them used twice.
            $statistics->add(new ListTallies(...$number < 4 ? array_map(static fn(ListTally $one): ListTally => $one->and($one), $some) : [...$some, $this->tally('unit == "a"', type: $type->id)]), new ListTallies());
            $statistics->tidy(new \DateTimeImmutable('2027-01-01 11:00:00'), CountLists::DAYS, CountLists::MOST_OF_A_TYPE);
            self::assertLessThanOrEqual(200, \count($this->rows()));
        }

        // THEN
        self::assertEquals([3], $this->connection->fetchFirstColumn("SELECT calls FROM list_shapes WHERE shape LIKE '%unit%'"));
        self::assertSame('2027-01-01 11:00:00', $this->connection->fetchOne('SELECT left_out_at FROM list_counts'));
    }

    public function testWhatNobodyUsesAndWhatAFormerVersionHadGoes(): void
    {
        // GIVEN
        $type = $this->define('contract', [['name' => 'unit', 'kind' => 'integer', 'filterable' => true]]);
        $statistics = new DbalListStatistics($this->connection);
        $now = new \DateTimeImmutable('2027-02-01 10:00:00');
        $statistics->add(new ListTallies($this->tally('n1 == 1', at: '2027-01-02 09:59:59', type: $type->id), $this->tally('n2 == 1', at: '2027-01-02 10:00:00', type: $type->id)), new ListTallies());

        // WHEN
        $statistics->tidy($now, 30, 200);

        // THEN
        self::assertSame([1], array_map(static fn(array $row): int => str_contains((string) $row['shape'], 'n2') ? 1 : 0, $this->rows()));
        self::assertSame('2027-01-02 09:59:59', $this->connection->fetchOne('SELECT since FROM list_counts'));

        // WHEN
        $this->connection->executeStatement('UPDATE types SET active_major = 2');
        $statistics->add(new ListTallies($this->tally('n1 == 1', at: '2027-02-01 10:00:00', type: $type->id, major: 2)), new ListTallies());
        $statistics->tidy($now, 30, 200);
        $this->connection->executeStatement('UPDATE types SET active_major = 1');

        // THEN
        self::assertEquals([2], array_column($this->rows(), 'major'));
        self::assertEquals([[2, '2027-02-01 10:00:00']], $this->connection->fetchAllNumeric('SELECT major, since FROM list_counts'));
    }

    public function testItTidiesWhileSomebodyWritesObjectsOfTheType(): void
    {
        // GIVEN
        $type = $this->define('contract', [['name' => 'unit', 'kind' => 'integer', 'filterable' => true]]);
        $statistics = new DbalListStatistics($this->connection);
        $statistics->add(new ListTallies($this->tally('n1 == 1', type: $type->id)), new ListTallies());
        $this->connection->executeStatement('UPDATE types SET active_major = 2');
        $other = $this->otherConnection();

        // SQLite has one lock for everything.
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $other->beginTransaction();
            $other->executeStatement('UPDATE types SET last_change = last_change + 1');
        }

        // WHEN
        $statistics->tidy(new \DateTimeImmutable('2027-01-01 11:00:00'), 30, 200);
        $other->close();
        $this->connection->executeStatement('UPDATE types SET active_major = 1');

        // THEN
        self::assertSame([], $this->rows());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT major FROM list_counts'));
    }

    public function testItGivesWayToAWriterAndLeavesTheConnectionAsItWas(): void
    {
        // GIVEN
        $statistics = new DbalListStatistics($this->connection);
        $tallies = new ListTallies($this->tally('n1 == 1'));
        $platform = $this->connection->getDatabasePlatform();
        $settings = fn(): mixed => $this->connection->fetchOne(match (true) {
            $platform instanceof PostgreSQLPlatform => 'SHOW lock_timeout',
            $platform instanceof AbstractMySQLPlatform => 'SELECT @@innodb_lock_wait_timeout',
            default => 'PRAGMA busy_timeout',
        });
        $before = $settings();
        $statistics->add($tallies, new ListTallies());
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->executeStatement('UPDATE list_shapes SET calls = calls');

        // WHEN
        $since = microtime(true);
        $isWritten = $statistics->add($tallies, new ListTallies());
        $waited = microtime(true) - $since;
        $other->rollBack();
        $other->close();

        // THEN
        self::assertFalse($isWritten);
        self::assertLessThan(1.5, $waited);
        self::assertSame($before, $settings());
        self::assertTrue($statistics->add($tallies, new ListTallies()));
        self::assertEquals(2, $this->rows()[0]['calls']);
    }

    public function testAListThatTookTooLongIsMeasured(): void
    {
        // GIVEN
        $type = $this->define('ticket', [['name' => 'points', 'kind' => 'integer', 'filterable' => true]]);
        $measures = new RequestMeasures();
        $measures->begin();
        $reader = new MeasuredObjectReader(new DbalObjectReader($this->connection, new ObjectQueryCompiler($this->connection)), $measures);
        $query = ObjectQuery::page(VisibleType::everything($type), $type->definition->fields, null, new ObjectSort(), new PageSize(5), null);

        // WHEN
        try {
            $reader->snapshot(static function ($snapshot) use ($query): never {
                $snapshot->read($query);

                throw new ReadInterrupted(new \RuntimeException());
            });
        } catch (ReadInterrupted) {
        }

        // THEN
        self::assertSame($query, $measures->finish(RouteName::none(), null, 503)->list?->query);
    }

    private function tally(string $filter, int $microseconds = 1_000, string $at = '2027-01-01 10:00:00', ?TypeId $type = null, int $major = 1): ListTally
    {
        $lists = new CountedLists();

        return ListTally::one($type ?? $lists->type->id, new MajorVersion($major), ListShape::of($lists->query($filter)), $microseconds, new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
    }

    /** @return list<array<string, string|int|float|null>> */
    private function rows(): array
    {
        /** @var list<array<string, string|int|float|null>> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM list_shapes ORDER BY hash');

        return $rows;
    }
}
