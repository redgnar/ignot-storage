<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalDefinitionLock implements DefinitionLock
{
    /** Any number, as long as nothing else in the database locks the same one. */
    private const int POSTGRESQL_KEY = 7_401_964_283;

    /** MariaDB shares the names of locks between databases, and allows 64 characters. */
    private const string MARIADB_NAME = "SHA2(CONCAT(DATABASE(), '.type_definition'), 256)";

    private const string POSTGRESQL_LOCK_NOT_AVAILABLE = '55P03';

    /** In seconds. */
    private const int LONGEST_WAIT = 60;

    public function __construct(private Connection $connection, private int $seconds = 5) {}

    public function hold(callable $work): void
    {
        $platform = $this->connection->getDatabasePlatform();

        try {
            match (true) {
                $platform instanceof AbstractMySQLPlatform => $this->holdOutsideATransaction($work),
                $platform instanceof PostgreSQLPlatform => $this->holdForTheSession(fn() => $this->connection->transactional(static fn() => $work()), $this->seconds),
                default => $this->holdTheFile($work),
            };
        } catch (DriverException $exception) {
            throw self::isTaken($exception) ? new DefinitionLockTaken($exception) : $exception;
        }
    }

    public function holdForLong(callable $work): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->hold($work);

            return;
        }

        try {
            // The build of an index waits for every transaction that is older. It holds nobody up meanwhile.
            $this->holdForTheSession($work, self::LONGEST_WAIT);
        } catch (DriverException $exception) {
            throw self::isTaken($exception) ? new DefinitionLockTaken($exception) : $exception;
        }
    }

    /**
     * @param callable(): mixed $work
     *
     * @param-immediately-invoked-callable $work
     */
    private function holdForTheSession(callable $work, int $longestWait): void
    {
        $until = microtime(true) + $this->seconds;

        // A query that waited for the lock would be waited for by the build of an index, and PostgreSQL would end one of them.
        while ($this->connection->fetchOne(\sprintf('SELECT pg_try_advisory_lock(%d)', self::POSTGRESQL_KEY)) !== true) {
            if (microtime(true) >= $until) {
                throw new DefinitionLockTaken();
            }

            usleep(50_000);
        }

        try {
            $this->connection->executeStatement(\sprintf("SET lock_timeout = '%ds'", $longestWait));
            $work();
        } finally {
            $this->connection->fetchOne(\sprintf('SELECT pg_advisory_unlock(%d)', self::POSTGRESQL_KEY));
            $this->connection->executeStatement('RESET lock_timeout');
        }
    }

    private static function isTaken(DriverException $exception): bool
    {
        return $exception instanceof DeadlockException || $exception instanceof LockWaitTimeoutException || $exception->getSQLState() === self::POSTGRESQL_LOCK_NOT_AVAILABLE;
    }

    /** MariaDB commits a transaction when a table is created. */
    private function holdOutsideATransaction(callable $work): void
    {
        $taken = $this->connection->fetchOne(\sprintf('SELECT GET_LOCK(%s, %d)', self::MARIADB_NAME, $this->seconds));

        if (!\in_array($taken, [1, '1'], true)) {
            throw new DefinitionLockTaken();
        }

        try {
            // A write to the objects of a type that is pointed at holds its row.
            $this->connection->executeStatement(\sprintf('SET innodb_lock_wait_timeout = %d', $this->seconds));
            $work();
        } finally {
            $this->connection->fetchOne(\sprintf('SELECT RELEASE_LOCK(%s)', self::MARIADB_NAME));
        }
    }

    /** SQLite has one lock for the whole file, taken by the first write, even of no rows. */
    private function holdTheFile(callable $work): void
    {
        $this->connection->transactional(function () use ($work): void {
            $this->connection->executeStatement(\sprintf('PRAGMA busy_timeout = %d', $this->seconds * 1000));
            $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
            $work();
        });
    }
}
