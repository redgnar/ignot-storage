<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalWriteTransaction implements WriteTransaction
{
    private const int ATTEMPTS = 3;

    public function __construct(private Connection $connection) {}

    public function run(callable $work): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->attempt($work);
            } catch (LockWaitTimeoutException $exception) {
                throw new WriteInterrupted($exception);
            } catch (DeadlockException|UniqueConstraintViolationException $exception) {
                // Two writes that create the same object both find that there is none.
                if ($attempt === self::ATTEMPTS) {
                    throw new WriteInterrupted($exception);
                }
            }
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function attempt(callable $work): mixed
    {
        $platform = $this->connection->getDatabasePlatform();

        // By default MariaDB refuses to change a row that changed after the transaction first read
        // anything, and looking for a missing row blocks the creation of others.
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $this->connection->transactional(function () use ($work, $platform): mixed {
            // SQLite has one lock for the whole file, taken by the first write, even of no rows.
            if ($platform instanceof SQLitePlatform) {
                $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
            }

            return $work();
        });
    }
}
