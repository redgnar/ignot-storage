<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\ObjectFilter;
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

        if ($query->filter !== null) {
            $select->andWhere($this->condition($select, $query->filter));
        }

        return $select->addOrderBy('d.id', $direction);
    }

    private function condition(QueryBuilder $part, ObjectFilter $filter): string
    {
        return match (true) {
            $filter instanceof EveryFilter => $this->joined($part, ' AND ', $filter->filters),
            $filter instanceof AnyFilter => $this->joined($part, ' OR ', $filter->filters),
            $filter instanceof FieldPresence => $this->column($filter->field->name->value) . ($filter->present ? ' IS NOT NULL' : ' IS NULL'),
            $filter instanceof FieldComparison => \sprintf('%s %s %s', $this->column($filter->field->name->value), match ($filter->operator) {
                ComparisonOperator::Equal => '=',
                ComparisonOperator::NotEqual => '<>',
                default => $filter->operator->value,
            }, self::parameter($part, $filter->value)),
            default => throw new \LogicException(\sprintf('No SQL for "%s".', $filter::class)),
        };
    }

    /** @param list<ObjectFilter> $filters */
    private function joined(QueryBuilder $part, string $with, array $filters): string
    {
        return '(' . implode($with, array_map(fn(ObjectFilter $filter): string => $this->condition($part, $filter), $filters)) . ')';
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
