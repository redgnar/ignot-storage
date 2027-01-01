<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\DependentIds;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\QueryFinding;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Type;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\StructureValue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Counts what was read and what time is left, so it serves one request only.
 *
 * @phpstan-import-type Row from FileRow
 */
final class DbalObjectSnapshot implements ObjectSnapshot
{
    /** Every column of every entry on a page counts, and of every opened object. */
    private const int MAX_VALUES = 100_000;

    /** SQLite joins the fewest queries into one. */
    private const int OWNERS_AT_ONCE = 100;

    /** Texts of a few megabytes each would not fit in the memory, so their length is asked for first. */
    private const int MAX_CHARACTERS = 10_000_000;

    private int $left = self::MAX_VALUES;

    private int $charactersLeft = self::MAX_CHARACTERS;

    /** @param float|null $until when to give up */
    public function __construct(private readonly Connection $connection, private readonly ObjectQueryCompiler $compiler, private readonly ?float $until = null) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        if ($query->size === null) {
            return $this->named($query, $query->ids ?? throw new \LogicException('Nothing says how many objects to read.'));
        }

        $rows = $query->ids === null ? $this->rowsOf($query, $this->page($query, $query->size->value + 1)) : $this->rows($query);
        $more = \count($rows) > $query->size->value;
        $rows = \array_slice($rows, 0, $query->size->value);

        // One object can always be read, however much it holds.
        return $this->views($query->type, $query->fields, $rows, $more, \count($rows) === 1 ? null : 'limit');
    }

    public function ids(ObjectQuery $query): ObjectIds
    {
        $size = $query->size ?? throw new \LogicException('Nothing says how many objects to read.');

        return new ObjectIds(...$this->page($query, $size->value));
    }

    public function firstDependents(VisibleType $type, ObjectIds $owners, int $each): DependentIds
    {
        $field = $type->type->definition->fields->owner() ?? throw new \LogicException('Its objects depend on nothing.');
        $dependents = new DependentIds();

        foreach (array_chunk(iterator_to_array($owners, false), self::OWNERS_AT_ONCE) as $some) {
            foreach ($this->fetch($this->compiler->dependents($type, $field, $each, ...$some)) as $row) {
                $dependents->add(new ObjectId((string) $row['owner_id']), new ObjectId((string) $row['id']));
            }
        }

        return $dependents;
    }

    public function files(Type $type, FileIds $ids): StoredFiles
    {
        $select = $this->connection->createQueryBuilder()->select('*')->from(TypeTableNames::files($type->definition->name));
        $select->where('id IN (' . $select->createNamedParameter(array_map(static fn(FileId $id): string => $id->value, iterator_to_array($ids, false)), ArrayParameterType::STRING) . ')');
        /** @var list<Row> $rows */
        $rows = $this->fetch($select);

        return new StoredFiles(...array_map(FileRow::read(...), $rows));
    }

    /** @return list<ObjectId> in the order of the query */
    private function page(ObjectQuery $query, int $limit): array
    {
        $ids = [];

        foreach ($this->compiler->compile($query) as $part) {
            array_push($ids, ...array_map(static fn(array $row): ObjectId => new ObjectId((string) $row['id']), $this->fetch($part->setMaxResults($limit - \count($ids)))));

            if (\count($ids) >= $limit) {
                break;
            }
        }

        return $ids;
    }

    /**
     * @param list<ObjectId> $ids
     *
     * @return list<array<string, string|int|float|bool|null>> in the order of the ids
     */
    private function rowsOf(ObjectQuery $query, array $ids): array
    {
        $rows = $ids === [] ? [] : array_column($this->rows($query->found(new ObjectIds(...$ids))), null, 'id');

        return array_map(static fn(ObjectId $id): array => $rows[$id->value], $ids);
    }

    /** @return list<array<string, string|int|float|bool|null>> */
    private function rows(ObjectQuery $query): array
    {
        $rows = [];

        foreach ($this->compiler->compile($query) as $part) {
            array_push($rows, ...$this->fetch($part));
        }

        return $rows;
    }

    private function named(ObjectQuery $query, ObjectIds $ids): ObjectViews
    {
        $this->charactersLeft = min($this->charactersLeft, $query->characters ?? \PHP_INT_MAX);
        $this->take(\count($ids) * self::columns($query->fields), 'select');
        $rows = [];

        foreach ($this->compiler->compile($query) as $select) {
            $this->takeTexts($select, $query->fields);
            array_push($rows, ...$this->fetch($select));
        }

        return $this->views($query->type, $query->fields, $rows, false, 'select');
    }

    /**
     * @param list<array<string, string|int|float|bool|null>> $rows
     * @param string|null $parameter the one to blame when the lists are too long, null to read them however long they are
     */
    private function views(Type $type, Fields $fields, array $rows, bool $more, ?string $parameter): ObjectViews
    {
        // The registry is of now already, what is in the tables of the former version is not any more, and a field can have another classification.
        if (isset($rows[0]) && [(int) $rows[0]['active_major'], (int) $rows[0]['active_minor']] !== [$type->version->major->value, $type->version->minor->value]) {
            throw new TypeChangedMeanwhile();
        }

        try {
            return $this->viewsBy($type, $fields, $rows, $more, $parameter);
        } catch (ValueNotValid $refusal) {
            /** @var array{int|numeric-string, int|numeric-string} $version */
            $version = $this->connection->fetchNumeric('SELECT active_major, active_minor FROM types WHERE id = ?', [$type->id->value]);

            // Somebody wrote a value that only the definition after this one allows.
            throw [(int) $version[0], (int) $version[1]] === [$type->version->major->value, $type->version->minor->value] ? $refusal : new TypeChangedMeanwhile($refusal);
        }
    }

    /** @param list<array<string, string|int|float|bool|null>> $rows */
    private function viewsBy(Type $type, Fields $fields, array $rows, bool $more, ?string $parameter): ObjectViews
    {
        /** @var list<array{id: string, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string, ...<string, string|int|float|bool|null>}> $rows */
        $entries = $this->entries($type, $fields, array_map(static fn(array $row): ObjectId => new ObjectId($row['id']), $rows), $parameter);
        $views = [];

        foreach ($rows as $row) {
            $registry = RegistryRow::read($row);
            $views[] = new ObjectView(
                new ObjectId($row['id']),
                $registry->revision,
                $registry->created,
                $registry->changed,
                $fields,
                new ObjectContent($fields, ...self::values($fields, $row, 'f'), ...$entries[$row['id']] ?? []),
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
    private function entries(Type $type, Fields $fields, array $objects, ?string $parameter): array
    {
        $lists = [];

        foreach ($objects === [] ? [] : self::lists($fields) as $list) {
            $select = $this->compiler->entries($type, $list, ...$objects);
            $columns = \count($list->fields());

            if ($parameter !== null) {
                $select->setMaxResults(intdiv($this->left, $columns) + 1);
            }

            if ($parameter === 'select') {
                $this->takeTexts($select, $list->fields());
            }

            $entries = [];
            $rows = $this->fetch($select);

            if ($parameter !== null) {
                $this->take(\count($rows) * $columns, $parameter);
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

    /** @throws QueryNotValid */
    private function take(int $values, string $parameter): void
    {
        if (($this->left -= $values) < 0) {
            throw new QueryNotValid(new QueryFinding($parameter, 'query.too_many_values', \sprintf('These objects have more than %d values in their lists and in what is opened. Ask for fewer objects or fields.', self::MAX_VALUES)));
        }
    }

    /** @throws QueryNotValid */
    private function takeTexts(QueryBuilder $select, Fields $fields): void
    {
        $texts = self::texts($fields, 'f');

        if ($texts === []) {
            return;
        }

        $platform = $this->connection->getDatabasePlatform();
        // One sum of them all would be nested too deep for MariaDB.
        $sums = array_map(static fn(string $column): string => \sprintf('SUM(%s) AS %s', $platform->getLengthExpression($column), $column), $texts);
        $sum = $this->connection->createQueryBuilder()
            ->select(...$sums)
            ->from('(' . $select->getSQL() . ')', 'texts')
            ->setParameters($select->getParameters(), $select->getParameterTypes());

        if (($this->charactersLeft -= (int) array_sum($this->fetch($sum)[0])) < 0) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_large', \sprintf('The objects to be opened have texts of more than %d characters. Ask for fewer objects, or leave the long texts out.', self::MAX_CHARACTERS)));
        }
    }

    /** @return list<string> the columns that hold texts */
    private static function texts(Fields $fields, string $prefix): array
    {
        $columns = [];

        foreach ($fields as $index => $field) {
            if ($field instanceof TextField || $field instanceof ExternalAddressField) {
                $columns[] = $prefix . $index;
            } elseif ($field instanceof StructureField) {
                array_push($columns, ...self::texts($field->fields, $prefix . $index . '_'));
            }
        }

        return $columns;
    }

    private static function columns(Fields $fields): int
    {
        $columns = 0;

        foreach ($fields as $field) {
            $columns += $field instanceof StructureField ? \count($field->fields) : 1;
        }

        return $columns;
    }

    /** @return list<ListField> */
    private static function lists(Fields $fields): array
    {
        return array_values(array_filter(iterator_to_array($fields), static fn(Field $field): bool => $field instanceof ListField));
    }

    /** @return list<array<string, string|int|float|bool|null>> */
    private function fetch(QueryBuilder $select): array
    {
        /** @var list<array<string, string|int|float|bool|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            ($this->until === null ? '' : $this->limit($this->until)) . $select->getSQL(),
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
            } elseif ($field instanceof MaskedField && $row[$prefix . $index] !== null) {
                $values[] = new NamedValue($field->name, $field->read((string) $row[$prefix . $index]));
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
