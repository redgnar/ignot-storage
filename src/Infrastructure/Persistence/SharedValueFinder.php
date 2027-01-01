<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\FailedObject;
use App\Application\Migrations\FailedObjects;
use App\Application\Objects\TakenValue;
use App\Application\Types\SharedValue;
use App\Application\Types\SharedValues;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\UniqueRules;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ingot\Error\ErrorReport;

/** Finds the objects of a data table that share values, without an index. The values themselves stay in the database. */
final readonly class SharedValueFinder
{
    public function __construct(private Connection $connection) {}

    /** @param array<int, UniqueFields> $rules by their places in the definition */
    public function values(string $table, array $rules): SharedValues
    {
        $values = [];

        foreach ($rules as $place => $fields) {
            /** @var array{one: string, objects: int|numeric-string} $group */
            foreach ($this->connection->fetchAllAssociative($this->groups($table, $fields) . ' ORDER BY one LIMIT ' . (SharedValues::MAX - \count($values))) as $group) {
                /** @var list<string> $ids */
                $ids = $this->connection->fetchFirstColumn(
                    \sprintf('SELECT d.id FROM %1$s d JOIN %1$s g ON %2$s WHERE g.id = ? ORDER BY d.id LIMIT %3$d', $table, $this->same($fields, 'g'), SharedValue::NAMED),
                    [$group['one']],
                );
                $values[] = new SharedValue($place, $fields, (int) $group['objects'], new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids)));
            }

            if (\count($values) === SharedValues::MAX) {
                break;
            }
        }

        return new SharedValues(...$values);
    }

    /**
     * The first objects that are not listed in another table, each with one that it shares a value with.
     *
     * @param string $listed the table that has their ids as object_id
     */
    public function objects(string $table, UniqueRules $rules, string $listed, int $limit): FailedObjects
    {
        $columns = $joins = $shared = [];
        $rules = iterator_to_array($rules);

        foreach ($rules as $number => $fields) {
            $group = 'g' . $number;
            $columns[] = \sprintf('CASE WHEN %1$s.one = %2$s THEN %1$s.other ELSE %1$s.one END AS o%3$d', $group, $this->text('d.id'), $number);
            $joins[] = \sprintf('LEFT JOIN (%s) %s ON %s', $this->groups($table, $fields), $group, $this->same($fields, $group));
            $shared[] = $group . '.one IS NOT NULL';
        }

        if ($rules === []) {
            return new FailedObjects();
        }

        /** @var list<array<string, string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(\sprintf(
            'SELECT d.id, %s FROM %s d %s WHERE (%s) AND NOT EXISTS (SELECT 1 FROM %s r WHERE r.object_id = d.id) ORDER BY d.id LIMIT %d',
            implode(', ', $columns),
            $table,
            implode(' ', $joins),
            implode(' OR ', $shared),
            $listed,
            $limit,
        ));

        return new FailedObjects(...array_map(static fn(array $row): FailedObject => new FailedObject(new ObjectId((string) $row['id']), self::findings($row, $rules)), $rows));
    }

    /**
     * @param array<string, string|null> $row
     * @param array<int, UniqueFields> $rules
     */
    private static function findings(array $row, array $rules): ErrorReport
    {
        $findings = [];

        foreach ($rules as $number => $fields) {
            $other = $row['o' . $number];

            if ($other !== null) {
                $findings[] = new TakenValue($fields, new ObjectId($other))->finding();
            }
        }

        return ErrorReport::of(...$findings);
    }

    /** Each set of values that several objects have, with the ids of two of them. Who has no value in one of the fields is in none. */
    private function groups(string $table, UniqueFields $fields): string
    {
        $columns = $this->columns($fields);

        return \sprintf(
            'SELECT %1$s, MIN(%2$s) AS one, MAX(%2$s) AS other, COUNT(*) AS objects FROM %3$s WHERE %4$s GROUP BY %1$s HAVING COUNT(*) > 1',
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
