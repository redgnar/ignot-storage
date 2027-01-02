<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\ListTallies;
use App\Application\Diagnostics\Port\ListStatistics;
use App\Domain\Types\Type;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalListStatistics implements ListStatistics
{
    private const int ATTEMPTS = 3;

    /** In milliseconds. The lock of SQLite is that of every writer. */
    private const int PATIENCE = 200;

    private const string POSTGRESQL_LOCK_NOT_AVAILABLE = '55P03';

    private const array COUNTED = ['type_id', 'major', 'hash', 'shape', 'calls', 'total', 'longest', 'logarithms', 'first_at', 'last_at', 'faded_at', 'weight'];

    /** How many shapes fade at once, so that nobody waits for it. */
    private const int FADING = 100;

    public function __construct(private Connection $connection) {}

    public function add(ListTallies $tallies, ListTallies $leftOut): bool
    {
        $floors = $this->floors();
        $timedSince = $this->timedSince();
        $shapes = $counts = [];

        foreach ($tallies as $tally) {
            $type = $tally->type->value;
            $document = ShapeDocument::write($tally->shape);
            $hash = hash('sha256', $document);
            $of = $type . ' ' . $tally->major->value;
            $since = min($counts[$of][2] ?? self::moment($tally->first), self::moment($tally->first));
            $counts[$of] = [$type, $tally->major->value, $since, null];
            // With other lookups they took another time. That they were asked for still counts.
            $times = self::moment($tally->first) <= ($timedSince[$of] ?? '') ? [0, 0, 0, 0] : [$tally->calls, $tally->total, $tally->longest, $tally->logarithms];
            $shapes[$of . $hash] = [
                $type, $tally->major->value, $hash, $document, ...$times,
                self::moment($tally->first), self::moment($tally->last), self::moment($tally->first), $tally->calls + ($floors[$type] ?? 0),
            ];
        }

        foreach ($leftOut as $gone) {
            $of = $gone->type->value . ' ' . $gone->major->value;
            $counts[$of] = [$gone->type->value, $gone->major->value, $counts[$of][2] ?? self::moment($gone->first), self::moment($gone->last)];
        }

        // Workers that lock the same rows in the same order do not meet in a deadlock.
        ksort($counts);
        ksort($shapes);

        return $this->briefly(function () use ($counts, $shapes): void {
            $this->upsert('list_counts', ['type_id', 'major', 'since', 'left_out_at'], ['type_id', 'major'], array_values($counts), ['left_out_at' => 'COALESCE(%2$s, %1$s)']);
            $this->upsert('list_shapes', self::COUNTED, ['type_id', 'major', 'hash'], array_values($shapes), [
                'calls' => '%1$s + %2$s',
                'total' => '%1$s + %2$s',
                'longest' => 'CASE WHEN %1$s < %2$s THEN %2$s ELSE %1$s END',
                'logarithms' => '%1$s + %2$s',
                'last_at' => 'CASE WHEN %1$s < %2$s THEN %2$s ELSE %1$s END',
                // A new one begins with the weight of the lightest, and one that is there has it already.
                'weight' => '%1$s + %3$s',
            ]);
        });
    }

    public function forgetTimes(Type $type, \DateTimeImmutable $now): void
    {
        $this->upsert('list_counts', ['type_id', 'major', 'since', 'timed_since'], ['type_id', 'major'], [[$type->id->value, $type->version->major->value, self::moment($now), self::moment($now)]], ['timed_since' => '%2$s']);
        $this->connection->executeStatement('UPDATE list_shapes SET calls = 0, total = 0, longest = 0, logarithms = 0 WHERE type_id = ?', [$type->id->value]);
    }

    public function tidy(\DateTimeImmutable $now, int $days, int $most): void
    {
        /** @var list<array{type_id: string, major: int|numeric-string, hash: string}> $gone */
        $gone = $this->connection->fetchAllAssociative(
            'SELECT s.type_id, s.major, s.hash FROM list_shapes s JOIN types t ON t.id = s.type_id WHERE s.last_at < ? OR s.major < t.active_major',
            [self::moment($now->modify(\sprintf('-%d days', $days)))],
        );
        /** @var list<string> $full */
        $full = $this->connection->fetchFirstColumn('SELECT type_id FROM list_shapes GROUP BY type_id HAVING COUNT(*) > ?', [$most], [ParameterType::INTEGER]);

        foreach ($full as $type) {
            /** @var list<array{type_id: string, major: int|numeric-string, hash: string}> $sorted */
            $sorted = $this->connection->fetchAllAssociative('SELECT type_id, major, hash FROM list_shapes WHERE type_id = ? ORDER BY weight DESC, last_at DESC, hash', [$type]);
            array_push($gone, ...\array_slice($sorted, $most));
        }

        $this->fade($now);

        if ($gone === []) {
            return;
        }

        // Read before, because a DELETE that reads types locks their rows on MariaDB, and writes of objects wait for them.
        /** @var list<array{type_id: string, major: int|numeric-string}> $former */
        $former = $this->connection->fetchAllAssociative('SELECT c.type_id, c.major FROM list_counts c JOIN types t ON t.id = c.type_id WHERE c.major < t.active_major ORDER BY c.type_id, c.major');

        $this->briefly(function () use ($gone, $former, $full, $now): void {
            // In the order of add().
            foreach ($former as $one) {
                $this->connection->delete('list_counts', $one);
            }

            $this->connection->executeStatement('UPDATE list_counts SET left_out_at = ? WHERE type_id IN (?)', [self::moment($now), $full], [1 => ArrayParameterType::STRING]);

            foreach ($gone as $one) {
                $this->connection->delete('list_shapes', $one);
            }
        });
    }

    /** After ten days a third of what was counted is taken away, so that the numbers stay those of about the last 30 days. */
    private function fade(\DateTimeImmutable $now): void
    {
        /** @var list<array{type_id: string, major: int|numeric-string, hash: string, calls: int|numeric-string, total: int|numeric-string, logarithms: float|numeric-string, faded_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT type_id, major, hash, calls, total, logarithms, faded_at FROM list_shapes WHERE faded_at <= ? ORDER BY type_id, major, hash LIMIT %d', self::FADING), [self::moment($now->modify('-10 days'))]);

        if ($rows === []) {
            return;
        }

        $this->briefly(function () use ($rows, $now): void {
            foreach ($rows as $row) {
                $calls = (int) $row['calls'];
                $less = intdiv($calls, 3);
                $part = $calls === 0 ? 0 : $less / $calls;
                $total = (int) ($row['total'] * $part);
                // Taken off and not set, because others add to it. The last conditions are for a second worker that does the same, and for forgetTimes().
                $this->connection->executeStatement(
                    'UPDATE list_shapes SET calls = calls - ?, total = total - ?, logarithms = logarithms - ?, faded_at = ? WHERE type_id = ? AND major = ? AND hash = ? AND faded_at = ? AND calls >= ?',
                    [$less, $total, $row['logarithms'] * $part, self::moment($now), $row['type_id'], $row['major'], $row['hash'], $row['faded_at'], $calls],
                );
            }
        });
    }

    /** @return array<string, string> when the lookups changed, by the id of the type and its major version */
    private function timedSince(): array
    {
        /** @var list<array{type_id: string, major: int|numeric-string, timed_since: string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT type_id, major, timed_since FROM list_counts WHERE timed_since IS NOT NULL');

        return array_column(array_map(static fn(array $row): array => [$row['type_id'] . ' ' . $row['major'], $row['timed_since']], $rows), 1, 0);
    }

    /** @return array<string, int> by the ids of the types that have all the shapes they may have: the weight of their lightest */
    private function floors(): array
    {
        /** @var array<string, int|numeric-string> $floors */
        $floors = $this->connection->fetchAllKeyValue('SELECT type_id, MIN(weight) FROM list_shapes GROUP BY type_id HAVING COUNT(*) >= ?', [CountLists::MOST_OF_A_TYPE], [ParameterType::INTEGER]);

        return array_map(intval(...), $floors);
    }

    /**
     * @param list<string> $columns
     * @param list<string> $key
     * @param list<list<string|int|float|null>> $rows
     * @param array<string, string> $sums what becomes of a column of a row that is there: %1$s is its value, %2$s the new one
     */
    private function upsert(string $table, array $columns, array $key, array $rows, array $sums): void
    {
        $isMariaDb = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $new = static fn(string $column): string => $isMariaDb ? \sprintf('VALUES(%s)', $column) : 'excluded.' . $column;
        $sets = [];

        foreach ($sums as $column => $sum) {
            $sets[] = $column . ' = ' . \sprintf($sum, $table . '.' . $column, $new($column), $new(\in_array('calls', $columns, true) ? 'calls' : $column));
        }

        $row = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';
        $this->connection->executeStatement(\sprintf(
            'INSERT INTO %s (%s) VALUES %s %s %s',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, \count($rows), $row)),
            $isMariaDb ? 'ON DUPLICATE KEY UPDATE' : \sprintf('ON CONFLICT (%s) DO UPDATE SET', implode(', ', $key)),
            implode(', ', $sets),
        ), array_merge(...$rows));
    }

    /**
     * @param \Closure(): void $work
     *
     * @return bool false when others were in the way all the time
     */
    private function briefly(\Closure $work): bool
    {
        $platform = $this->connection->getDatabasePlatform();
        // Whoever uses the connection next waits as long as before.
        [$read, $set] = match (true) {
            $platform instanceof SQLitePlatform => ['PRAGMA busy_timeout', 'PRAGMA busy_timeout = %d'],
            $platform instanceof AbstractMySQLPlatform => ['SELECT @@innodb_lock_wait_timeout', 'SET innodb_lock_wait_timeout = %d'],
            default => [null, ''],
        };
        $before = $read === null ? 0 : $this->connection->fetchOne($read);

        if ($read !== null) {
            $this->connection->executeStatement(\sprintf($set, $platform instanceof SQLitePlatform ? self::PATIENCE : 1));
        }

        try {
            return $this->attempt($work, self::ATTEMPTS);
        } catch (DriverException $exception) {
            if ($exception instanceof LockWaitTimeoutException || $exception instanceof DeadlockException || $exception->getSQLState() === self::POSTGRESQL_LOCK_NOT_AVAILABLE) {
                return false;
            }

            throw $exception;
        } finally {
            if (is_numeric($before) && $read !== null && $this->connection->isConnected()) {
                $this->connection->executeStatement(\sprintf($set, $before));
            }
        }
    }

    /** @param \Closure(): void $work */
    private function attempt(\Closure $work, int $left): true
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        try {
            $this->connection->transactional(function () use ($work, $platform): void {
                if ($platform instanceof PostgreSQLPlatform) {
                    $this->connection->executeStatement(\sprintf("SET LOCAL lock_timeout = '%dms'", self::PATIENCE));
                }

                $work();
            });
        } catch (DeadlockException $exception) {
            return $left === 1 ? throw $exception : $this->attempt($work, $left - 1);
        }

        return true;
    }

    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
