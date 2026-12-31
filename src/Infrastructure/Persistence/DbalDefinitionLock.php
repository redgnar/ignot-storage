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
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->holdOutsideATransaction($work);

            return;
        }

        $this->connection->transactional(function () use ($work): void {
            $this->lockUntilTheTransactionEnds();
            $work();
        });
    }

    public function holdForLong(callable $work): void
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->holdForTheSession($work);

            return;
        }

        $this->hold($work);
    }

    /** PostgreSQL builds an index beside the writes only outside a transaction. */
    private function holdForTheSession(callable $work): void
    {
        $taken = false;

        try {
            $this->connection->executeStatement(\sprintf("SET lock_timeout = '%ds'", $this->seconds));
            $this->connection->fetchOne(\sprintf('SELECT pg_advisory_lock(%d)', self::POSTGRESQL_KEY));
            $taken = true;
            // The build of an index waits for every transaction that is older. It holds nobody up meanwhile.
            $this->connection->executeStatement(\sprintf("SET lock_timeout = '%ds'", self::LONGEST_WAIT));
            $work();
        } catch (DriverException $exception) {
            throw self::isTaken($exception) ? new DefinitionLockTaken($exception) : $exception;
        } finally {
            if ($taken) {
                $this->connection->fetchOne(\sprintf('SELECT pg_advisory_unlock(%d)', self::POSTGRESQL_KEY));
            }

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
        } catch (DeadlockException|LockWaitTimeoutException $exception) {
            throw new DefinitionLockTaken($exception);
        } finally {
            $this->connection->fetchOne(\sprintf('SELECT RELEASE_LOCK(%s)', self::MARIADB_NAME));
        }
    }

    private function lockUntilTheTransactionEnds(): void
    {
        try {
            if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement(\sprintf("SET LOCAL lock_timeout = '%ds'", $this->seconds));
                $this->connection->fetchOne(\sprintf('SELECT pg_advisory_xact_lock(%d)', self::POSTGRESQL_KEY));

                return;
            }

            // SQLite has one lock for the whole file, taken by the first write, even of no rows.
            $this->connection->executeStatement(\sprintf('PRAGMA busy_timeout = %d', $this->seconds * 1000));
            $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
        } catch (DriverException $exception) {
            throw self::isTaken($exception) ? new DefinitionLockTaken($exception) : $exception;
        }
    }
}
