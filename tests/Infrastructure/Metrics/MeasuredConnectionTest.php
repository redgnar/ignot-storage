<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Infrastructure\Metrics\MeasuringMiddleware;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MeasuredConnectionTest extends TestCase
{
    public function testEveryQueryIsCountedOnceAlsoOneThatFails(): void
    {
        // GIVEN
        $measures = new RequestMeasures();
        $connection = self::connection($measures);
        $measures->begin();

        // WHEN
        $connection->executeStatement('CREATE TABLE a (b INTEGER)');
        $connection->transactional(static fn(Connection $connection): int|string => $connection->insert('a', ['b' => 7]));
        $rows = $connection->fetchAllAssociative('SELECT b FROM a WHERE b > ?', [1]);

        try {
            $connection->fetchOne('SELECT nothing FROM a');
            self::fail('There is no such column.');
        } catch (DriverException) {
        }

        // THEN
        $measured = self::finished($measures);
        self::assertSame([['b' => 7]], $rows);
        self::assertSame(4, $measured->queries);
        self::assertGreaterThan(0, $measured->secondsInDatabase);
        self::assertLessThan($measured->seconds, $measured->secondsInDatabase);
    }

    /** SQLite finds the rows while they are fetched. */
    public function testTheTimeOfTheRowsBelongsToTheDatabase(): void
    {
        // GIVEN
        $measures = new RequestMeasures();
        $connection = self::connection($measures);
        $slow = 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 300000) SELECT i FROM n WHERE i > 299999';
        $measures->begin();

        // WHEN
        $connection->fetchAllAssociative($slow . ' OR i = ?', [0]);

        // THEN
        $measured = self::finished($measures);
        self::assertGreaterThan($measured->seconds / 2, $measured->secondsInDatabase);
    }

    #[TestWith(['SELECT id FROM a WHERE id = 1 FOR UPDATE', true])]
    #[TestWith(['SELECT id FROM a WHERE id = 1 FOR NO KEY UPDATE', true])]
    #[TestWith(['SELECT id FROM a WHERE id = 1 FOR KEY SHARE', true])]
    #[TestWith(['SELECT id FROM a WHERE id = 1 FOR SHARE', true])]
    #[TestWith(['SELECT id FROM a WHERE id = 1 LOCK IN SHARE MODE', true])]
    #[TestWith(['SELECT pg_advisory_xact_lock_shared(1, hashtext(?))', true])]
    #[TestWith(['UPDATE types SET id = id WHERE 1 = 0', true])]
    #[TestWith(['UPDATE types SET last_change = last_change + 1 WHERE id = ?', true])]
    #[TestWith(['UPDATE data_a_objects SET rev = 2 WHERE id = ?', false])]
    #[TestWith(['SELECT id FROM a WHERE id = 1', false])]
    #[TestWith(["SET LOCAL lock_timeout = '5s'", false])]
    public function testItKnowsWhatAsksForALock(string $sql, bool $asks): void
    {
        // THEN
        self::assertSame($asks, \App\Infrastructure\Metrics\MeasuredConnection::asksForLock($sql));
    }

    private static function finished(RequestMeasures $measures): MeasuredRequest
    {
        return $measures->finish(RouteName::none(), null, 200);
    }

    private static function connection(RequestMeasures $measures): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new MeasuringMiddleware($measures)]));
        $connection->getNativeConnection();

        return $connection;
    }
}
