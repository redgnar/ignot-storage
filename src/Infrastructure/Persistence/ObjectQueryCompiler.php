<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Filter\TextSearch;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;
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
    private const string ACTIVE = '(SELECT t.active_major FROM types t WHERE t.id = :type) AS active_major, (SELECT t.active_minor FROM types t WHERE t.id = :type) AS active_minor';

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
            $columns[] = \sprintf('%s AS f%d', $this->shown($type, $field, 'e.'), $index);
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from(TypeTableNames::part($type->definition->name, $type->version->major, $list->name), 'e')
            ->orderBy('parent_id')
            ->addOrderBy(TypeTableNames::POSITION);

        // One of which every field is hidden would say that it is there, also to whoever only counts them.
        return $select->where($this->anyOf($list->fields(), 'e.'))->andWhere($select->expr()->in('parent_id', array_map(static fn(ObjectId $id): string => $select->createNamedParameter($id->value), $objects)));
    }

    /** The ids of the first visible objects that depend on each of the owners, with that of the owner. */
    public function dependents(VisibleType $type, ReferenceField $owner, int $each, ObjectId ...$owners): QueryBuilder
    {
        $select = $this->connection->createQueryBuilder()->select('id', 'owner_id');
        $visible = $type->rows === null ? '' : \sprintf(' AND (%s)', $this->condition($select, $type->type, $type->rows, true));
        $column = 'd.' . $this->connection->quoteSingleIdentifier($owner->name->value);
        $every = array_map(fn(ObjectId $id): string => \sprintf(
            'SELECT id, owner_id FROM (SELECT d.id, %1$s AS owner_id FROM %2$s WHERE %1$s = %3$s%4$s ORDER BY d.id LIMIT %5$d) few',
            $column,
            $this->tables($type),
            $select->createNamedParameter($id->value),
            $visible,
            $each,
        ), $owners);

        return $select->from('(' . implode(' UNION ALL ', $every) . ')', 'every_owner');
    }

    /**
     * Leaves only the rows of visible objects.
     *
     * @param string $id the column with the id of the object, with the name of its table: without that it would be the one of the condition
     */
    public function within(QueryBuilder $select, VisibleType $type, string $id): QueryBuilder
    {
        return $type->rows === null
            ? $select
            : $select->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s WHERE d.id = %s AND (%s))', $this->tables($type), $id, $this->condition($select, $type->type, $type->rows, true)));
    }

    /** The table of the objects, as "d", and those the condition of a profile needs beside it. */
    private function tables(VisibleType $type): string
    {
        $tables = self::data($type->type) . ' d';

        foreach (self::usedIn($type->rows, true) as $structure) {
            $tables .= \sprintf(' JOIN %s %2$s ON %2$s.parent_id = d.id', TypeTableNames::part($type->type->definition->name, $type->type->version->major, $structure->name), self::alias($structure));
        }

        return $tables;
    }

    private static function data(Type $type): string
    {
        return TypeTableNames::data($type->definition->name, $type->version->major);
    }

    private function select(ObjectQuery $query): QueryBuilder
    {
        $type = $query->type;
        $structures = self::usedIn($query->filter, $query->ids !== null) + self::usedIn($query->rows, $query->ids !== null);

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
            $select->andWhere($this->condition($select, $type, $query->filter, $query->ids !== null));
        }

        if ($query->rows !== null) {
            $select->andWhere($this->condition($select, $type, $query->rows, $query->ids !== null));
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
            } elseif ($field instanceof MaskedField) {
                $columns[] = \sprintf('%s AS f%d', $this->shown($type, $field, 'd.'), $index);
                $structures += $field->field instanceof StructureField ? [$field->name->value => $field->field] : [];
            } elseif ($field instanceof StructureField) {
                $structures[$field->name->value] = $field;

                foreach ($field->fields as $number => $inner) {
                    $columns[] = \sprintf('%s AS f%d_%d', $this->shown($type, $inner, self::alias($field) . '.'), $index, $number);
                }
            }
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from(self::data($type), 'd')
            ->setParameter('type', $type->id->value)
            ->join('d', TypeTableNames::objects($type->definition->name), 'o', 'o.id = d.id');

        foreach ($structures as $structure) {
            $alias = self::alias($structure);
            $select->join('d', TypeTableNames::part($type->definition->name, $type->version->major, $structure->name), $alias, $alias . '.parent_id = d.id');
        }

        return $select;
    }

    /**
     * The value of a field, or no more of it than its mask leaves: an empty text when there is a value and nothing of it is shown.
     *
     * @param string $table the one that has its column, with a dot
     */
    private function shown(Type $type, Field $field, string $table): string
    {
        $column = $table . $this->connection->quoteSingleIdentifier($field->name->value);

        if (!$field instanceof MaskedField) {
            return $column;
        }

        $platform = $this->connection->getDatabasePlatform();
        $length = $platform->getLengthExpression($column);

        return match (true) {
            $field->field instanceof StructureField => \sprintf("CASE WHEN %s THEN '' END", $this->anyOf($field->field->fields, self::alias($field->field) . '.')),
            $field->field instanceof ListField => \sprintf(
                "CASE WHEN EXISTS (SELECT 1 FROM %s m WHERE m.parent_id = d.id AND (%s)) THEN '' END",
                TypeTableNames::part($type->definition->name, $type->version->major, $field->name),
                $this->anyOf($field->field->fields(), 'm.'),
            ),
            $field->shows() === MaskedPart::LastCharacters => \sprintf(
                "CASE WHEN %s >= %d THEN %s WHEN %s IS NOT NULL THEN '' END",
                $length,
                MaskedField::LEAST_CHARACTERS,
                $platform->getSubstringExpression($column, \sprintf('%s - %d', $length, MaskedField::SHOWN_CHARACTERS - 1)),
                $column,
            ),
            $field->shows() === MaskedPart::Year => $platform->getSubstringExpression(\sprintf('CAST(%s AS CHAR(10))', $column), '1', '4'),
            default => \sprintf("CASE WHEN %s IS NOT NULL THEN '' END", $column),
        };
    }

    /** Whether one of the fields has a value. */
    private function anyOf(Fields $fields, string $table): string
    {
        return implode(' OR ', array_map(fn(Field $field): string => $table . $this->connection->quoteSingleIdentifier($field->name->value) . ' IS NOT NULL', iterator_to_array($fields)));
    }

    /** @param bool $ofFew whether the rest of the query leaves few objects, so that their entries are looked up and not those that match */
    private function condition(QueryBuilder $part, Type $type, ObjectFilter $filter, bool $ofFew): string
    {
        return match (true) {
            $filter instanceof EveryFilter => $this->joined($part, $type, ' AND ', $filter->filters, $ofFew),
            $filter instanceof AnyFilter => $this->joined($part, $type, ' OR ', $filter->filters, $ofFew),
            $filter instanceof EntryFilter => $this->entry($part, $type, $filter, $ofFew),
            $filter instanceof TextSearch => $this->search($part, $type, $filter, $ofFew),
            $filter instanceof FieldPresence => $this->column($filter->field) . ($filter->present ? ' IS NOT NULL' : ' IS NULL'),
            $filter instanceof FieldComparison => \sprintf('%s %s %s', $this->column($filter->field), match ($filter->operator) {
                ComparisonOperator::Equal => '=',
                ComparisonOperator::NotEqual => '<>',
                default => $filter->operator->value,
            }, self::parameter($part, $filter->value)),
            default => throw new \LogicException(\sprintf('No SQL for "%s".', $filter::class)),
        };
    }

    private function search(QueryBuilder $part, Type $type, TextSearch $filter, bool $ofFew): string
    {
        $alone = self::searchedAlone($filter, $ofFew);
        $found = \sprintf("%s LIKE %s ESCAPE '!'", $this->column($filter->field, true), $part->createNamedParameter(SearchText::within($filter->part->value)));

        return match (true) {
            // Whoever has no text does not have the part either.
            !$filter->contains => \sprintf('(%s) IS NOT TRUE', $found),
            $alone !== null => \sprintf('d.id IN (SELECT %1$s.parent_id FROM %2$s %1$s WHERE %3$s)', self::alias($alone), TypeTableNames::part($type->definition->name, $type->version->major, $alone->name), $found),
            default => $found,
        };
    }

    /** MariaDB reads a structure beside each object ten times slower than all of them by themselves. */
    private static function searchedAlone(TextSearch $filter, bool $ofFew): ?StructureField
    {
        return $filter->field->part instanceof StructureField && $filter->contains && !$ofFew ? $filter->field->part : null;
    }

    private function entry(QueryBuilder $part, Type $type, EntryFilter $filter, bool $ofFew): string
    {
        $entries = TypeTableNames::part($type->definition->name, $type->version->major, $filter->list->name) . ' e';
        $condition = $this->condition($part, $type, $filter->condition, $ofFew);

        // Each database starts from the index of the entries for the first, and MariaDB collects every entry for NOT EXISTS.
        return match (true) {
            !$filter->some => \sprintf('(SELECT 1 FROM %s WHERE e.parent_id = d.id AND %s LIMIT 1) IS NULL', $entries, $condition),
            $ofFew => \sprintf('EXISTS (SELECT 1 FROM %s WHERE e.parent_id = d.id AND %s)', $entries, $condition),
            default => \sprintf('d.id IN (SELECT e.parent_id FROM %s WHERE %s)', $entries, $condition),
        };
    }

    /** @param list<ObjectFilter> $filters */
    private function joined(QueryBuilder $part, Type $type, string $with, array $filters, bool $ofFew): string
    {
        return '(' . implode($with, array_map(fn(ObjectFilter $filter): string => $this->condition($part, $type, $filter, $ofFew), $filters)) . ')';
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

    private function column(LocatedField $field, bool $folded = false): string
    {
        $table = match (true) {
            $field->part === null => 'd',
            $field->part instanceof StructureField => self::alias($field->part),
            $field->part instanceof ListField => 'e',
        };

        return $table . '.' . $this->connection->quoteSingleIdentifier($folded ? TypeTableNames::folded($field->field->name) : $field->field->name->value);
    }

    private static function alias(StructureField $structure): string
    {
        return 's_' . $structure->name->value;
    }

    /** @return array<string, StructureField> those that have to stand beside the objects, by their names */
    private static function usedIn(?ObjectFilter $filter, bool $ofFew): array
    {
        if ($filter instanceof EveryFilter || $filter instanceof AnyFilter) {
            return array_merge(...array_map(static fn(ObjectFilter $one): array => self::usedIn($one, $ofFew), $filter->filters));
        }

        $structure = $filter instanceof FieldComparison || $filter instanceof FieldPresence || ($filter instanceof TextSearch && self::searchedAlone($filter, $ofFew) === null) ? $filter->field->part : null;

        return $structure instanceof StructureField ? [$structure->name->value => $structure] : [];
    }

    private static function parameter(QueryBuilder $part, SimpleValue $value): string
    {
        $stored = StoredValue::of($value);

        return $part->createNamedParameter($stored, StoredValue::type($stored));
    }
}
