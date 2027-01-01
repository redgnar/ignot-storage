<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Diagnostics\Advice\AdviseOnType;
use App\Application\Diagnostics\CommandRun;
use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\DiagnoseStore;
use App\Application\Diagnostics\ListTallies;
use App\Application\Diagnostics\ListTally;
use App\Application\Diagnostics\Shape\ListShape;
use App\Application\Diagnostics\StoreCommand;
use App\Application\Types\ChangeLookups;
use App\Application\Types\SentLookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Infrastructure\Diagnostics\DbalCommandRuns;
use App\Infrastructure\Diagnostics\DbalListCounts;
use App\Infrastructure\Diagnostics\DbalListStatistics;
use App\Infrastructure\Diagnostics\DbalStoredAmounts;
use App\Tests\Application\Diagnostics\CountedLists;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** What a diagnosis reads, on every database. */
final class DiagnoseTest extends ObjectsConformanceTestCase
{
    public function testTimesFromBeforeTheLookupsChangedAreForgottenAndUsesAreNot(): void
    {
        // GIVEN
        $type = $this->defineContract();
        $statistics = new DbalListStatistics($this->connection);
        $statistics->add(new ListTallies($this->tally($type, 'unit == 1', 2_000_000, '-1 hour')), new ListTallies());

        // WHEN
        $change = self::getContainer()->get(ChangeLookups::class);
        self::assertInstanceOf(ChangeLookups::class, $change);
        $change(new TypeName('contract'), new SentLookups('{"lookups": [{"equal": ["unit"], "sort": "status"}]}'));
        $afterwards = $this->shapes($type);
        // What a worker still had in its memory.
        $statistics->add(new ListTallies($this->tally($type, 'unit == 1', 2_000_000, '-1 hour')), new ListTallies());
        $late = $this->shapes($type);
        $statistics->add(new ListTallies($this->tally($type, 'unit == 1', 3_000, '+1 minute')), new ListTallies());
        $new = $this->shapes($type);
        $change(new TypeName('contract'), new SentLookups('{"lookups": [{"equal": ["unit"], "sort": "status"}]}'));
        $same = $this->shapes($type);

        // THEN
        self::assertSame([[0, 0.0, 0.0]], $afterwards);
        self::assertSame([[0, 0.0, 0.0]], $late);
        self::assertSame([[1, 0.003, 0.003]], $new);
        self::assertSame($new, $same, 'The same lookups again change nothing.');
    }

    public function testTheSameLookupsInAnotherOrderForgetNothing(): void
    {
        // GIVEN
        $type = $this->defineContract();
        $change = self::getContainer()->get(ChangeLookups::class);
        self::assertInstanceOf(ChangeLookups::class, $change);
        $change(new TypeName('contract'), new SentLookups('{"lookups": [{"equal": ["unit"], "sort": "status"}, {"equal": ["status"], "sort": "unit"}]}'));
        new DbalListStatistics($this->connection)->add(new ListTallies($this->tally($type, 'unit == 1', 3_000, '+1 minute')), new ListTallies());

        // WHEN
        $change(new TypeName('contract'), new SentLookups('{"lookups": [{"equal": ["status"], "sort": "unit"}, {"equal": ["unit"], "sort": "status"}]}'));

        // THEN
        self::assertSame([[1, 0.003, 0.003]], $this->shapes($type));
    }

    public function testWhatWasCountedFades(): void
    {
        // GIVEN
        $type = $this->defineContract();
        $statistics = new DbalListStatistics($this->connection);
        $tally = $this->tally($type, 'unit == 1', 1_000, '-10 days');

        for ($calls = 1; $calls < 90; ++$calls) {
            $tally = $tally->and($this->tally($type, 'unit == 1', $calls === 1 ? 2_000 : 1_000, 'now'));
        }

        $statistics->add(new ListTallies($tally), new ListTallies());
        $now = new \DateTimeImmutable();

        // WHEN
        $statistics->tidy($now->modify('-1 minute'), CountLists::DAYS, CountLists::MOST_OF_A_TYPE);
        $before = $this->shapes($type);
        $statistics->tidy($now, CountLists::DAYS, CountLists::MOST_OF_A_TYPE);
        $statistics->tidy($now, CountLists::DAYS, CountLists::MOST_OF_A_TYPE);

        // THEN
        self::assertSame([90, 0.091], [$before[0][0], $before[0][1]]);
        $after = iterator_to_array(new DbalListCounts($this->connection)->of($type, new \DateTimeImmutable('-30 days')), false)[0];
        self::assertEqualsWithDelta([60, 0.091 * 2 / 3, $before[0][2], 0.002], [$after->calls, $after->total, $after->typical, $after->longest], 0.000_001);
    }

    public function testTheLastRunOfACommandIsKept(): void
    {
        // GIVEN
        $runs = new DbalCommandRuns($this->connection);
        $at = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));

        // WHEN
        $runs->keep(StoreCommand::CheckTypes, new CommandRun($at, true));
        $runs->keep(StoreCommand::CheckTypes, new CommandRun($at, true));
        $first = $runs->last(StoreCommand::CheckTypes);
        $runs->keep(StoreCommand::CheckTypes, new CommandRun($at->modify('+1 day'), false));

        // THEN
        self::assertEquals(new CommandRun($at, true), $first);
        self::assertEquals(new CommandRun($at->modify('+1 day'), false), $runs->last(StoreCommand::CheckTypes));
        self::assertNull($runs->last(StoreCommand::PurgeFiles));
    }

    public function testItCountsNoFurtherThanItIsAsked(): void
    {
        // GIVEN
        $type = $this->defineContract();

        for ($number = 1; $number <= 3; ++$number) {
            $this->write($this->connection, 'contract', $number, '{"unit": 1}');
        }

        $this->connection->insert('profiles', ['name' => 'reader', 'description' => 'Reads.', 'document' => '{}']);
        $this->connection->insert('access_tokens', ['hash' => str_repeat('a', 64), 'profile' => 'reader', 'given' => '{}', 'actor' => 'me', 'ends_at' => '2027-01-01 10:00:00']);
        $amounts = new DbalStoredAmounts($this->connection);

        // THEN
        self::assertSame([2, 3], [$amounts->objects($type, 2), $amounts->objects($type, 5)]);
        self::assertSame([0, 1], [$amounts->tokensEndedBefore(new \DateTimeImmutable('2027-01-01 10:00:00 UTC'), 5), $amounts->tokensEndedBefore(new \DateTimeImmutable('2027-01-01 10:00:01 UTC'), 5)]);
    }

    /** The database itself refuses whatever would change something, and somebody is writing meanwhile. */
    public function testItOnlyReadsAndWaitsForNobody(): void
    {
        // GIVEN
        $type = $this->defineContract();
        $slow = $this->tally($type, 'unit == 1 and status == 2', 500_000, 'now');

        for ($calls = 1; $calls < AdviseOnType::LEAST_CALLS; ++$calls) {
            $slow = $slow->and($slow);
        }

        new DbalListStatistics($this->connection)->add(new ListTallies($slow), new ListTallies());
        $other = $this->otherConnection();
        $other->beginTransaction();

        foreach (['types SET last_change = last_change', 'list_shapes SET calls = calls', 'list_counts SET major = major'] as $change) {
            $other->executeStatement('UPDATE ' . $change);
        }

        $platform = $this->connection->getDatabasePlatform();
        [$only, $back] = match (true) {
            $platform instanceof PostgreSQLPlatform => ['SET default_transaction_read_only = on', 'SET default_transaction_read_only = off'],
            $platform instanceof AbstractMySQLPlatform => ['SET SESSION TRANSACTION READ ONLY', 'SET SESSION TRANSACTION READ WRITE'],
            default => ['PRAGMA query_only = 1', 'PRAGMA query_only = 0'],
        };
        $this->connection->executeStatement($only);
        $diagnose = self::getContainer()->get(DiagnoseStore::class);
        self::assertInstanceOf(DiagnoseStore::class, $diagnose);

        // WHEN
        $since = microtime(true);
        $diagnosis = $diagnose();
        $took = microtime(true) - $since;
        $other->executeStatement('UPDATE list_shapes SET calls = calls');
        $other->commit();
        $other->close();
        $this->connection->executeStatement($back);

        // THEN
        self::assertLessThan(1, $took);
        self::assertSame('few_objects', $diagnosis->types[0]->slow[0]->advice->obstacle?->value);
    }

    private function defineContract(): Type
    {
        return $this->define('contract', [['name' => 'unit', 'kind' => 'integer', 'filterable' => true], ['name' => 'status', 'kind' => 'integer', 'filterable' => true]]);
    }

    private function tally(Type $type, string $filter, int $microseconds, string $at): ListTally
    {
        $filter = strtr($filter, ['unit == 1' => "unit == 'a'", 'status == 2' => "status == 'b'"]);

        return ListTally::one($type->id, $type->version->major, ListShape::of(new CountedLists()->query($filter)), $microseconds, new \DateTimeImmutable($at));
    }

    /** @return list<array{int, float, float}> the calls, and the total and the typical time */
    private function shapes(Type $type): array
    {
        $shapes = iterator_to_array(new DbalListCounts($this->connection)->of($type, new \DateTimeImmutable('-30 days')), false);

        return array_map(static fn(CountedShape $one): array => [$one->calls, $one->total, round($one->typical, 9)], $shapes);
    }
}
