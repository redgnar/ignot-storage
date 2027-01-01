<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\ListField;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalObjectReader implements ObjectReader
{
    private const array TIMED_OUT = ['57014', '70100'];

    private const int TABLE_CHANGED = 1412;

    /** @param int $seconds the longest a page may take, where the database can be told */
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private int $seconds = 5) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        if ($query->ids === null) {
            return $this->snapshot(static fn(ObjectSnapshot $snapshot): ObjectViews => $snapshot->read($query));
        }

        $read = fn(): ObjectViews => new DbalObjectSnapshot($this->connection, $this->compiler)->read($query);
        $lists = array_any(iterator_to_array($query->fields), static fn(Field $field): bool => $field instanceof ListField);

        // Whoever changes an object has locked it, and one query is always of one state.
        return $lists && !$this->connection->isTransactionActive() ? $this->atOnce($read) : $read();
    }

    public function snapshot(\Closure $work): mixed
    {
        try {
            return $this->atOnce(fn(): mixed => $work(new DbalObjectSnapshot($this->connection, $this->compiler, microtime(true) + $this->seconds)));
        } catch (DriverException $exception) {
            throw match (true) {
                \in_array($exception->getSQLState(), self::TIMED_OUT, true) => new ReadInterrupted($exception),
                // The column of a field that is not searchable any more goes while others read. DBAL does not know how SQLite says it.
                $exception instanceof InvalidFieldNameException, str_contains($exception->getMessage(), 'no such column') => new TypeChangedMeanwhile($exception),
                default => $exception,
            };
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read whose queries all see the same state
     * @param bool $again whether it is tried once more when a table was changed meanwhile
     *
     * @return T
     */
    private function atOnce(\Closure $read, bool $again = true): mixed
    {
        $platform = $this->connection->getDatabasePlatform();
        $isolation = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

        // MariaDB takes it for the next transaction, PostgreSQL for this one, and SQLite has no other.
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement($isolation);
        }

        try {
            return $this->connection->transactional(function () use ($read, $platform, $isolation): mixed {
                if ($platform instanceof PostgreSQLPlatform) {
                    $this->connection->executeStatement($isolation);
                }

                return $read();
            });
        } catch (DriverException $exception) {
            // MariaDB cannot show a table as it was before it was changed, so the state of now is read.
            if ($exception->getCode() !== self::TABLE_CHANGED) {
                throw $exception;
            }

            return $again ? $this->atOnce($read, false) : throw new TypeChangedMeanwhile($exception);
        }
    }
}
