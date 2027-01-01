<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\SharedValue;
use App\Application\Types\SharedValues;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** Finds the objects of a data table that share values, without an index. The values themselves stay in the database. */
final readonly class SharedValueFinder
{
    public function __construct(private Connection $connection) {}

    /** @param array<int, UniqueFields> $rules by their places in the definition */
    public function values(string $table, array $rules): SharedValues
    {
        $values = [];

        foreach ($rules as $place => $fields) {
            /** @var array{_one: string, _objects: int|numeric-string} $group */
            foreach ($this->connection->fetchAllAssociative($this->groups($table, $fields) . ' ORDER BY _one LIMIT ' . (SharedValues::MAX - \count($values))) as $group) {
                /** @var list<string> $ids */
                $ids = $this->connection->fetchFirstColumn(
                    \sprintf('SELECT d.id FROM %1$s d JOIN %1$s g ON %2$s WHERE g.id = ? ORDER BY d.id LIMIT %3$d', $table, $this->same($fields, 'g'), SharedValue::NAMED),
                    [$group['_one']],
                );
                $values[] = new SharedValue($place, $fields, (int) $group['_objects'], new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids)));
            }

            if (\count($values) === SharedValues::MAX) {
                break;
            }
        }

        return new SharedValues(...$values);
    }

    /**
     * Each object that shares a value, as id, and for each rule by its number one that it shares it with, as o0.
     *
     * @param non-empty-array<int, UniqueFields> $rules
     */
    public function objects(string $table, array $rules): string
    {
        $columns = $joins = $shared = [];

        foreach ($rules as $number => $fields) {
            $group = 'g' . $number;
            $columns[] = \sprintf('CASE WHEN %1$s._one = %2$s THEN %1$s._other ELSE %1$s._one END AS o%3$d', $group, $this->text('d.id'), $number);
            $joins[] = \sprintf('LEFT JOIN (%s) %s ON %s', $this->groups($table, $fields), $group, $this->same($fields, $group));
            $shared[] = $group . '._one IS NOT NULL';
        }

        return \sprintf('SELECT d.id, %s FROM %s d %s WHERE %s', implode(', ', $columns), $table, implode(' ', $joins), implode(' OR ', $shared));
    }

    /**
     * No field can have a name like _one.
     *
     * Each set of values that several objects have, with the ids of two of them. Who has no value in one of the fields is in none.
     */
    private function groups(string $table, UniqueFields $fields): string
    {
        $columns = $this->columns($fields);

        return \sprintf(
            'SELECT %1$s, MIN(%2$s) AS _one, MAX(%2$s) AS _other, COUNT(*) AS _objects FROM %3$s WHERE %4$s GROUP BY %1$s HAVING COUNT(*) > 1',
            implode(', ', $columns),
            $this->text('id'),
            $table,
            implode(' AND ', array_map(static fn(string $column): string => $column . ' IS NOT NULL', $columns)),
        );
    }

    private function same(UniqueFields $fields, string $group): string
    {
        return implode(' AND ', array_map(static fn(string $column): string => \sprintf('%s.%s = d.%2$s', $group, $column), $this->columns($fields)));
    }

    /** PostgreSQL finds no least uuid. */
    private function text(string $id): string
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? \sprintf('CAST(%s AS CHAR(36))', $id) : $id;
    }

    /** @return list<string> */
    private function columns(UniqueFields $fields): array
    {
        return array_map(fn(FieldName $name): string => $this->connection->quoteSingleIdentifier($name->value), iterator_to_array($fields, false));
    }
}
