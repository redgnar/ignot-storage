<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ObjectQuery;
use App\Domain\Types\Value\FieldValue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * The page is read in parts that follow one another, because an index serves each of them and
 * none serves "a greater value, or the same value and a greater id, or no value".
 */
final readonly class ObjectQueryCompiler
{
    public function __construct(private Connection $connection) {}

    /** @return \Generator<int, QueryBuilder> with the registry columns, and those of the fields as f0, f1 and so on */
    public function compile(ObjectQuery $query): \Generator
    {
        $sorted = $query->sort->field;
        $after = $query->after;
        $value = $after?->value;
        $beyond = $query->sort->descending ? '<' : '>';

        if ($sorted === null) {
            yield $this->after($this->select($query), $query);

            return;
        }

        $column = $this->column($sorted->name->value);

        if ($after === null) {
            yield $this->select($query)->andWhere($column . ' IS NOT NULL');
        } elseif ($value !== null) {
            $part = $this->after($this->select($query), $query);
            yield $part->andWhere($column . ' = ' . self::parameter($part, $value));
            $part = $this->select($query);
            yield $part->andWhere(\sprintf('%s %s %s', $column, $beyond, self::parameter($part, $value)));
        }

        if (!$sorted->required) {
            $part = $this->select($query)->andWhere($column . ' IS NULL');
            yield $value === null ? $this->after($part, $query) : $part;
        }
    }

    private function select(ObjectQuery $query): QueryBuilder
    {
        $type = $query->type;
        $columns = ['o.id', ...array_map(static fn(string $column): string => 'o.' . $column, RegistryRow::COLUMNS)];

        foreach ($query->fields as $index => $field) {
            $columns[] = \sprintf('%s AS f%d', $this->column($field->name->value), $index);
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from(TypeTableNames::data($type->definition->name, $type->version->major), 'd')
            ->join('d', TypeTableNames::objects($type->definition->name), 'o', 'o.id = d.id');
        $direction = $query->sort->descending ? 'DESC' : 'ASC';

        if ($query->sort->field !== null) {
            $select->addOrderBy($this->column($query->sort->field->name->value), $direction);
        }

        if ($query->id !== null) {
            $select->andWhere('d.id = ' . $select->createNamedParameter($query->id->value));
        }

        return $select->addOrderBy('d.id', $direction);
    }

    private function after(QueryBuilder $part, ObjectQuery $query): QueryBuilder
    {
        if ($query->after === null) {
            return $part;
        }

        $beyond = $query->sort->descending ? '<' : '>';
        $id = $part->createNamedParameter($query->after->id->value);

        // PostgreSQL would read the registry from its beginning without a condition of its own.
        return $part->andWhere(\sprintf('d.id %s %s', $beyond, $id), \sprintf('o.id %s %s', $beyond, $id));
    }

    private function column(string $name): string
    {
        return 'd.' . $this->connection->quoteSingleIdentifier($name);
    }

    private static function parameter(QueryBuilder $part, FieldValue $value): string
    {
        $stored = StoredValue::of($value);

        return $part->createNamedParameter($stored, StoredValue::type($stored));
    }
}
