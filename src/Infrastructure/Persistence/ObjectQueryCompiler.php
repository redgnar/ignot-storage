<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Type;
use App\Domain\Types\Value\SimpleValue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * The page is read in parts that follow one another, because an index serves each of them and
 * none serves "a greater value, or the same value and a greater id, or no value".
 */
final readonly class ObjectQueryCompiler
{
    /** The major version of the type in the same state as the objects. */
    private const string ACTIVE = '(SELECT t.active_major FROM types t WHERE t.id = :type) AS active_major';

    public function __construct(private Connection $connection) {}

    /** @return \Generator<int, QueryBuilder> with the registry columns, and those of the fields as f0, f1 and so on, or f1_0, f1_1 in a structure */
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

        $column = $this->column($sorted);

        if ($after === null) {
            yield $this->select($query)->andWhere($column . ' IS NOT NULL');
        } elseif ($value !== null) {
            $part = $this->after($this->select($query), $query);
            yield $part->andWhere($column . ' = ' . self::parameter($part, $value));
            $part = $this->select($query);
            yield $part->andWhere(\sprintf('%s %s %s', $column, $beyond, self::parameter($part, $value)));
        }

        if (!$sorted->isRequired()) {
            $part = $this->select($query)->andWhere($column . ' IS NULL');
            yield $value === null ? $this->after($part, $query) : $part;
        }
    }

    /** The entries of a list, as f0, f1 and so on, in the order of each object. */
    public function entries(Type $type, ListField $list, ObjectId ...$objects): QueryBuilder
    {
        $columns = ['parent_id'];

        foreach ($list->fields() as $index => $field) {
            $columns[] = \sprintf('%s AS f%d', $this->connection->quoteSingleIdentifier($field->name->value), $index);
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from(TypeTableNames::part($type->definition->name, $type->version->major, $list->name))
            ->orderBy('parent_id')
            ->addOrderBy(TypeTableNames::POSITION);

        return $select->where($select->expr()->in('parent_id', array_map(static fn(ObjectId $id): string => $select->createNamedParameter($id->value), $objects)));
    }

    /** The ids of the first objects that depend on each of the owners, with that of the owner. */
    public function dependents(Type $type, ReferenceField $owner, int $each, ObjectId ...$owners): QueryBuilder
    {
        $one = \sprintf('SELECT id, owner_id FROM (SELECT id, %2$s AS owner_id FROM %1$s WHERE %2$s = ? ORDER BY id LIMIT %3$d) few', TypeTableNames::data($type->definition->name, $type->version->major), $this->connection->quoteSingleIdentifier($owner->name->value), $each);

        return $this->connection->createQueryBuilder()
            ->select('id', 'owner_id')
            ->from('(' . implode(' UNION ALL ', array_fill(0, \count($owners), $one)) . ')', 'every_owner')
            ->setParameters(array_map(static fn(ObjectId $id): string => $id->value, array_values($owners)));
    }

    private function select(ObjectQuery $query): QueryBuilder
    {
        $type = $query->type;
        $structures = self::usedIn($query->filter);

        if ($query->sort->field?->part instanceof StructureField) {
            $structures[$query->sort->field->part->name->value] = $query->sort->field->part;
        }

        $select = $this->from($type, $query->fields, $structures);
        $direction = $query->sort->descending ? 'DESC' : 'ASC';

        if ($query->sort->field !== null) {
            $select->addOrderBy($this->column($query->sort->field), $direction);
        }

        if ($query->ids !== null) {
            $ids = array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($query->ids, false));
            $select->andWhere('d.id IN (' . $select->createNamedParameter($ids, ArrayParameterType::STRING) . ')');
        }

        if ($query->filter !== null) {
            $select->andWhere($this->condition($select, $type, $query->filter));
        }

        // MariaDB sorts the whole table unless the id is of the table that the index is on.
        $sorted = $query->sort->field?->part;

        return $select->addOrderBy($sorted instanceof StructureField ? self::alias($sorted) . '.parent_id' : 'd.id', $direction);
    }

    /** @param array<string, StructureField> $structures those that are needed besides the fields */
    private function from(Type $type, Fields $fields, array $structures): QueryBuilder
    {
        $columns = [self::ACTIVE, 'o.id', ...array_map(static fn(string $column): string => 'o.' . $column, RegistryRow::COLUMNS)];

        foreach ($fields as $index => $field) {
            if ($field instanceof SimpleField) {
                $columns[] = \sprintf('%s AS f%d', $this->column(new LocatedField($field)), $index);
            } elseif ($field instanceof StructureField) {
                $structures[$field->name->value] = $field;

                foreach ($field->fields as $number => $inner) {
                    \assert($inner instanceof SimpleField);
                    $columns[] = \sprintf('%s AS f%d_%d', $this->column(new LocatedField($inner, $field)), $index, $number);
                }
            }
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from(TypeTableNames::data($type->definition->name, $type->version->major), 'd')
            ->setParameter('type', $type->id->value)
            ->join('d', TypeTableNames::objects($type->definition->name), 'o', 'o.id = d.id');

        foreach ($structures as $structure) {
            $alias = self::alias($structure);
            $select->join('d', TypeTableNames::part($type->definition->name, $type->version->major, $structure->name), $alias, $alias . '.parent_id = d.id');
        }

        return $select;
    }

    private function condition(QueryBuilder $part, Type $type, ObjectFilter $filter): string
    {
        return match (true) {
            $filter instanceof EveryFilter => $this->joined($part, $type, ' AND ', $filter->filters),
            $filter instanceof AnyFilter => $this->joined($part, $type, ' OR ', $filter->filters),
            $filter instanceof EntryFilter => $this->entry($part, $type, $filter),
            $filter instanceof FieldPresence => $this->column($filter->field) . ($filter->present ? ' IS NOT NULL' : ' IS NULL'),
            $filter instanceof FieldComparison => \sprintf('%s %s %s', $this->column($filter->field), match ($filter->operator) {
                ComparisonOperator::Equal => '=',
                ComparisonOperator::NotEqual => '<>',
                default => $filter->operator->value,
            }, self::parameter($part, $filter->value)),
            default => throw new \LogicException(\sprintf('No SQL for "%s".', $filter::class)),
        };
    }

    private function entry(QueryBuilder $part, Type $type, EntryFilter $filter): string
    {
        $entries = TypeTableNames::part($type->definition->name, $type->version->major, $filter->list->name) . ' e';
        $condition = $this->condition($part, $type, $filter->condition);

        // Each database starts from the index of the entries for the first, and MariaDB collects every entry for NOT EXISTS.
        return $filter->some
            ? \sprintf('d.id IN (SELECT e.parent_id FROM %s WHERE %s)', $entries, $condition)
            : \sprintf('(SELECT 1 FROM %s WHERE e.parent_id = d.id AND %s LIMIT 1) IS NULL', $entries, $condition);
    }

    /** @param list<ObjectFilter> $filters */
    private function joined(QueryBuilder $part, Type $type, string $with, array $filters): string
    {
        return '(' . implode($with, array_map(fn(ObjectFilter $filter): string => $this->condition($part, $type, $filter), $filters)) . ')';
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

    private function column(LocatedField $field): string
    {
        $table = match (true) {
            $field->part === null => 'd',
            $field->part instanceof StructureField => self::alias($field->part),
            $field->part instanceof ListField => 'e',
        };

        return $table . '.' . $this->connection->quoteSingleIdentifier($field->field->name->value);
    }

    private static function alias(StructureField $structure): string
    {
        return 's_' . $structure->name->value;
    }

    /** @return array<string, StructureField> by their names */
    private static function usedIn(?ObjectFilter $filter): array
    {
        if ($filter instanceof EveryFilter || $filter instanceof AnyFilter) {
            return array_merge(...array_map(self::usedIn(...), $filter->filters));
        }

        $structure = $filter instanceof FieldComparison || $filter instanceof FieldPresence ? $filter->field->part : null;

        return $structure instanceof StructureField ? [$structure->name->value => $structure] : [];
    }

    private static function parameter(QueryBuilder $part, SimpleValue $value): string
    {
        $stored = StoredValue::of($value);

        return $part->createNamedParameter($stored, StoredValue::type($stored));
    }
}
