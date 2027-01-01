<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** Asks for a lock again and again instead of waiting long, because everybody who comes later waits behind it. */
final readonly class ShortWaits
{
    /** Below the second after which PostgreSQL ends one of two that wait for each other. */
    private const string POSTGRESQL_WAIT = "SET LOCAL lock_timeout = '500ms'";

    /** @param int $seconds how long it goes on asking */
    public function __construct(private Connection $connection, private int $seconds = 10) {}

    /**
     * Changes a table.
     *
     * @param int $wait in seconds, longer where MariaDB copies the table before it asks for the lock
     */
    public function execute(string $sql, int $wait = 1): void
    {
        $this->repeat(function () use ($sql, $wait): void {
            $platform = $this->connection->getDatabasePlatform();

            if ($platform instanceof AbstractMySQLPlatform) {
                $this->connection->executeStatement(\sprintf('SET STATEMENT lock_wait_timeout = %d, foreign_key_checks = 0 FOR %s', $wait, $sql));
            } elseif ($platform instanceof PostgreSQLPlatform) {
                $this->inOne(fn() => $this->connection->executeStatement($sql));
            } else {
                $this->connection->executeStatement($sql);
            }
        });
    }

    /** @param \Closure(): mixed $work in one transaction, and maybe more than once */
    public function transaction(\Closure $work): void
    {
        $this->repeat(function () use ($work): void {
            if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                $this->connection->executeStatement('SET innodb_lock_wait_timeout = 1');
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            $this->inOne($work);
        });
    }

    /** @param \Closure(): mixed $work */
    private function inOne(\Closure $work): void
    {
        $this->connection->transactional(function () use ($work): void {
            if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement(self::POSTGRESQL_WAIT);
            }

            $work();
        });
    }

    /** @param \Closure(): void $attempt */
    private function repeat(\Closure $attempt): void
    {
        $until = microtime(true) + $this->seconds;

        while (true) {
            try {
                $attempt();

                return;
            } catch (DriverException $exception) {
                if (!DbalDefinitionLock::isTaken($exception) || microtime(true) >= $until) {
                    throw $exception;
                }

                // Those who waited behind it go on meanwhile.
                usleep(100_000);
            }
        }
    }
}
