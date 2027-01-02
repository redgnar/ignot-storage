<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Objects\TakenValues;
use App\Domain\Objects\ObjectKey;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalWriteTransaction implements WriteTransaction
{
    private const int ATTEMPTS = 3;

    private const string POSTGRESQL_LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(private Connection $connection, private int $seconds = 5) {}

    public function run(callable $work, TypeName ...$types): mixed
    {
        $types = new TypeNames(...$types);

        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->attempt($work, $types);
            } catch (DeadlockException|UniqueConstraintViolationException|ValuesMet $exception) {
                // Two writes that create the same object both find that there is none.
                if ($attempt === self::ATTEMPTS) {
                    $this->refuseTaken($exception);

                    throw new WriteInterrupted($exception);
                }

                // Two writes that met would meet again.
                usleep(random_int(0, 20_000 * $attempt));
            } catch (DriverException $exception) {
                throw $exception instanceof LockWaitTimeoutException || $exception->getSQLState() === self::POSTGRESQL_LOCK_NOT_AVAILABLE
                    ? new WriteInterrupted($exception)
                    : $exception;
            }
        }
    }

    /** The next attempt finds who has the values, but by the definition only. */
    private function refuseTaken(\Exception $exception): void
    {
        if (!$exception instanceof ValuesMet) {
            return;
        }

        $holders = new DbalValueHolders($this->connection);
        // Nobody changes the table between the two in a transaction.
        $taken = $this->connection->transactional(static fn(): TakenValues => TakenValues::find($holders, $exception->type, $exception->id, $exception->content, $holders->checks($exception->type)));

        if (\count($taken) > 0) {
            throw ValueTaken::by($taken, new ObjectKey($exception->type->definition->name, $exception->id));
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function attempt(callable $work, TypeNames $types): mixed
    {
        $platform = $this->connection->getDatabasePlatform();

        // By default MariaDB refuses to change a row that changed after the transaction first read
        // anything, and looking for a missing row blocks the creation of others.
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET innodb_lock_wait_timeout = %d', $this->seconds));
            // Otherwise it can make a table of 1000 ids to join with, and lock every object of the type on the way.
            $this->connection->executeStatement('SET in_predicate_conversion_threshold = 0');
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $this->connection->transactional(function () use ($work, $types, $platform): mixed {
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement(\sprintf("SET LOCAL lock_timeout = '%ds'", $this->seconds));
            }

            // SQLite has one lock for the whole file, taken by the first write, even of no rows.
            if ($platform instanceof SQLitePlatform) {
                $this->connection->executeStatement(\sprintf('PRAGMA busy_timeout = %d', $this->seconds * 1000));
                $this->connection->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
            }

            foreach ($types as $type) {
                new TypeGate($this->connection)->enter($type);
            }

            return $work();
        });
    }
}
