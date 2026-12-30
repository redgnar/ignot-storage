<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\QueryFinding;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\StructureValue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;

final readonly class DbalObjectReader implements ObjectReader
{
    /** Every column of every entry on a page counts. */
    private const int MAX_PAGE_VALUES = 100_000;

    private const array TIMED_OUT = ['57014', '70100'];

    /** @param int $seconds the longest a page may take, where the database can be told */
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private int $seconds = 5) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        // Whoever changes an object has locked it, and one query is always of one state.
        if ($query->id !== null && ($this->connection->isTransactionActive() || self::lists($query->fields) === [])) {
            return $this->views($query);
        }

        try {
            return $this->snapshot(fn(): ObjectViews => $this->views($query, $query->id === null ? microtime(true) + $this->seconds : null));
        } catch (DriverException $exception) {
            throw \in_array($exception->getSQLState(), self::TIMED_OUT, true) ? new ReadInterrupted($exception) : $exception;
        }
    }

    /** @param \Closure(): ObjectViews $read whose queries all see the same state */
    private function snapshot(\Closure $read): ObjectViews
    {
        $platform = $this->connection->getDatabasePlatform();
        $isolation = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

        // MariaDB takes it for the next transaction, PostgreSQL for this one, and SQLite has no other.
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement($isolation);
        }

        return $this->connection->transactional(function () use ($read, $platform, $isolation): ObjectViews {
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement($isolation);
            }

            return $read();
        });
    }

    /** @param float|null $until when to give up */
    private function views(ObjectQuery $query, ?float $until = null): ObjectViews
    {
        $size = $query->size->value;
        $rows = [];

        foreach ($this->compiler->compile($query) as $part) {
            array_push($rows, ...$this->fetch($part->setMaxResults($size + 1 - \count($rows)), $until));

            if (\count($rows) > $size) {
                break;
            }
        }

        $more = \count($rows) > $size;
        /** @var list<array{id: string, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string, ...<string, string|int|float|bool|null>}> $rows */
        $rows = \array_slice($rows, 0, $size);
        $entries = $this->entries($query, array_map(static fn(array $row): ObjectId => new ObjectId($row['id']), $rows), $until);
        $views = [];

        foreach ($rows as $row) {
            $registry = RegistryRow::read($row);
            $views[] = new ObjectView(
                new ObjectId($row['id']),
                $registry->revision,
                $registry->created,
                $registry->changed,
                $query->fields,
                new ObjectContent($query->fields, ...self::values($query->fields, $row, 'f'), ...$entries[$row['id']] ?? []),
            );
        }

        return new ObjectViews($more, ...$views);
    }

    /**
     * @param list<ObjectId> $objects
     *
     * @return array<string, list<NamedValue>> the lists of each object, by its id
     *
     * @throws QueryNotValid
     */
    private function entries(ObjectQuery $query, array $objects, ?float $until): array
    {
        $lists = [];
        $left = self::MAX_PAGE_VALUES;

        foreach ($objects === [] ? [] : self::lists($query->fields) as $list) {
            $select = $this->compiler->entries($query->type, $list, ...$objects);
            $columns = \count($list->fields());

            // One object can always be read, however much it holds.
            if (\count($objects) > 1) {
                $select->setMaxResults(intdiv($left, $columns) + 1);
            }

            $entries = [];
            $rows = $this->fetch($select, $until);
            $left -= \count($rows) * $columns;

            if ($left < 0 && \count($objects) > 1) {
                throw new QueryNotValid(new QueryFinding('limit', 'query.too_many_entries', 'The lists of these objects are too long for one page. Ask for fewer objects or fields.'));
            }

            foreach ($rows as $row) {
                $values = self::values($list->fields(), $row, 'f');
                $entries[(string) $row['parent_id']][] = $list->of instanceof StructureField ? new StructureValue(new FieldValues($list->of->fields, ...$values)) : $values[0]->value;
            }

            foreach ($entries as $id => $values) {
                $lists[$id][] = new NamedValue($list->name, new ListValue($list->maxItems, ...$values));
            }
        }

        return $lists;
    }

    /** @return list<ListField> */
    private static function lists(Fields $fields): array
    {
        return array_values(array_filter(iterator_to_array($fields), static fn(Field $field): bool => $field instanceof ListField));
    }

    /** @return list<array<string, string|int|float|bool|null>> */
    private function fetch(QueryBuilder $select, ?float $until): array
    {
        /** @var list<array<string, string|int|float|bool|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            ($until === null ? '' : $this->limit($until)) . $select->getSQL(),
            $select->getParameters(),
            $select->getParameterTypes(),
        );

        return $rows;
    }

    /** @return string what the statement has to begin with */
    private function limit(float $until): string
    {
        $platform = $this->connection->getDatabasePlatform();
        // Zero would be no limit at all.
        $milliseconds = max(1, (int) (($until - microtime(true)) * 1000));

        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET LOCAL statement_timeout = %d', $milliseconds));
        }

        // Without the switch MariaDB collects every entry that meets a condition before it looks for the first object.
        return $platform instanceof MariaDBPlatform ? \sprintf("SET STATEMENT max_statement_time = %.3F, optimizer_switch = 'materialization=off' FOR ", $milliseconds / 1000) : '';
    }

    /**
     * @param array<string, string|int|float|bool|null> $row
     *
     * @return list<NamedValue>
     */
    private static function values(Fields $fields, array $row, string $prefix): array
    {
        $values = [];

        foreach ($fields as $index => $field) {
            if ($field instanceof SimpleField && $row[$prefix . $index] !== null) {
                $values[] = new NamedValue($field->name, StoredValue::read($field, $row[$prefix . $index]));
            } elseif ($field instanceof StructureField) {
                $inner = self::values($field->fields, $row, $prefix . $index . '_');

                if ($inner !== []) {
                    $values[] = new NamedValue($field->name, new StructureValue(new FieldValues($field->fields, ...$inner)));
                }
            }
        }

        return $values;
    }
}
