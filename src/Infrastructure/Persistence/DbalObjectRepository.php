<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectDeleted;
use App\Domain\Objects\Event\ObjectErased;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Type;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\ReferenceValue;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\StructureValue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalObjectRepository implements ObjectRepository
{
    /** SQLite takes the fewest in one statement. */
    private const int MAX_PARAMETERS = 32_000;

    public function __construct(private Connection $connection, private ObjectReader $objects) {}

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        return $this->findLocked($type, $id, false);
    }

    public function findToDelete(Type $type, ObjectId $id): ?DataObject
    {
        return $this->findLocked($type, $id, true);
    }

    public function lock(Type $type, ObjectIds $ids, bool $toDelete): void
    {
        $this->connection->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE id IN (?) ORDER BY id%s', TypeTableNames::objects($type->definition->name), $this->lockClause($toDelete)),
            [array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($ids, false))],
            [ArrayParameterType::STRING],
        );
    }

    public function save(Type $type, DataObject $object): void
    {
        foreach ($object->releaseEvents() as $event) {
            match (true) {
                $event instanceof ObjectCreated => $this->create($type, $object),
                $event instanceof ObjectChanged, $event instanceof ObjectRestored && !$event->wasDeleted => $this->change($type, $object, $event->fields),
                $event instanceof ObjectRestored => $this->bringBack($type, $object),
                $event instanceof ObjectDeleted => $this->delete($type, $object),
                $event instanceof ObjectErased => $this->erase($type, $object),
                default => throw new \LogicException(\sprintf('Nothing is written for %s.', $event::class)),
            };

            if ($type->definition->versioned) {
                $this->keepRevision($type, $object, $event instanceof ObjectRestored ? $event->from : null);
            }

            $this->recordChange($type, $object, $event);
        }
    }

    private function findLocked(Type $type, ObjectId $id, bool $toDelete): ?DataObject
    {
        /** @var array{deleted: bool|int, erased: bool|int, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string}|false $row */
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT deleted, erased, %s FROM %s WHERE id = ?', implode(', ', RegistryRow::COLUMNS), TypeTableNames::objects($type->definition->name)) . $this->lockClause($toDelete),
            [$id->value],
        );

        if ($row === false) {
            return null;
        }

        $registry = RegistryRow::read($row);
        $content = (bool) $row['deleted'] ? null : $this->objects->read(ObjectQuery::one($type, $id))->last()?->content;

        return new DataObject($id, $registry->revision, $content, $registry->created, $registry->changed, (bool) $row['erased']);
    }

    private function lockClause(bool $toDelete): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof SQLitePlatform => '',
            // The weaker lock of PostgreSQL lets others point at the object meanwhile.
            $platform instanceof PostgreSQLPlatform && !$toDelete => ' FOR NO KEY UPDATE',
            default => ' FOR UPDATE',
        };
    }

    private function create(Type $type, DataObject $object): void
    {
        $this->insertRows(TypeTableNames::objects($type->definition->name), ['id' => $object->id->value] + self::registryRow($type, $object));
        $this->insertContent($type, $object);
    }

    private function bringBack(Type $type, DataObject $object): void
    {
        $this->updateRegistry($type, $object);
        $this->insertContent($type, $object);
    }

    private function delete(Type $type, DataObject $object): void
    {
        $this->updateRegistry($type, $object);

        foreach ($type->definition->fields as $field) {
            if ($field instanceof StructureField || $field instanceof ListField) {
                $this->connection->delete(self::partTable($type, $field), ['parent_id' => $object->id->value]);
            }
        }

        $this->connection->delete(self::dataTable($type), ['id' => $object->id->value]);
    }

    private function erase(Type $type, DataObject $object): void
    {
        $this->delete($type, $object);

        if ($type->definition->versioned) {
            $this->connection->update(TypeTableNames::revisions($type->definition->name), ['content' => null], ['object_id' => $object->id->value]);
        }
    }

    private function updateRegistry(Type $type, DataObject $object): void
    {
        $this->updateRow(TypeTableNames::objects($type->definition->name), self::registryRow($type, $object), ['id' => $object->id->value]);
    }

    /** @return array<string, string|int|bool> */
    private static function registryRow(Type $type, DataObject $object): array
    {
        $field = $type->definition->fields->owner();
        $owner = $field === null ? null : $object->content?->valueOf($field->name);

        // The registry still knows the owner of a deleted object.
        return RegistryRow::write($object) + ($owner instanceof ReferenceValue ? ['owner_id' => $owner->id->value] : []);
    }

    private function insertContent(Type $type, DataObject $object): void
    {
        $id = $object->id->value;
        $this->insertRows(self::dataTable($type), ['id' => $id] + self::row($type->definition->fields, $object->content?->values));

        foreach ($type->definition->fields as $field) {
            if ($field instanceof StructureField) {
                $this->insertRows(self::partTable($type, $field), ['parent_id' => $id] + self::structureRow($field, $object));
            } elseif ($field instanceof ListField) {
                $this->insertRows(self::partTable($type, $field), ...self::entryRows($field, $object));
            }
        }
    }

    private function change(Type $type, DataObject $object, FieldNames $changed): void
    {
        $id = $object->id->value;
        $this->updateRegistry($type, $object);
        $row = array_filter(
            self::row($type->definition->fields, $object->content?->values),
            static fn(string $name): bool => $changed->has(new FieldName($name)),
            \ARRAY_FILTER_USE_KEY,
        );

        if ($row !== []) {
            $this->updateRow(self::dataTable($type), $row, ['id' => $id]);
        }

        foreach ($type->definition->fields as $field) {
            if (!$changed->has($field->name)) {
                continue;
            }

            if ($field instanceof StructureField) {
                $this->updateRow(self::partTable($type, $field), self::structureRow($field, $object), ['parent_id' => $id]);
            } elseif ($field instanceof ListField) {
                $this->connection->delete(self::partTable($type, $field), ['parent_id' => $id]);
                $this->insertRows(self::partTable($type, $field), ...self::entryRows($field, $object));
            }
        }
    }

    /** @param array<string, string|int|bool|null> ...$rows with the same columns */
    private function insertRows(string $table, array ...$rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_map($this->connection->quoteSingleIdentifier(...), array_keys($rows[0]));
        $places = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';

        foreach (array_chunk($rows, max(1, intdiv(self::MAX_PARAMETERS, \count($columns)))) as $some) {
            $values = array_merge(...array_map(array_values(...), $some));
            $this->connection->executeStatement(
                \sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), implode(', ', array_fill(0, \count($some), $places))),
                $values,
                array_map(StoredValue::type(...), $values),
            );
        }
    }

    /**
     * @param array<string, string|int|bool|null> $row
     * @param array<string, string> $key
     */
    private function updateRow(string $table, array $row, array $key): void
    {
        $row = $this->quoted($row);
        $this->connection->update($table, $row, $key, self::types($row));
    }

    private function keepRevision(Type $type, DataObject $object, ?RevisionNumber $restoredFrom): void
    {
        $this->connection->insert(TypeTableNames::revisions($type->definition->name), [
            'object_id' => $object->id->value,
            'rev' => $object->revision->value,
            'type_major' => $type->version->major->value,
            'type_minor' => $type->version->minor->value,
            'content' => $object->content?->toJson(),
            'created_at' => RegistryRow::moment($object->changed),
            'created_by' => $object->changed->by->value,
            'restored_rev' => $restoredFrom?->value,
        ]);
    }

    /** Last in the transaction: from here on, every other write to the type waits. */
    private function recordChange(Type $type, DataObject $object, ObjectEvent $event): void
    {
        $this->connection->executeStatement('UPDATE types SET last_change = last_change + 1 WHERE id = ?', [$type->id->value]);
        $operation = match (true) {
            $event instanceof ObjectCreated => ChangeOperation::Create,
            $event instanceof ObjectRestored => ChangeOperation::Restore,
            $event instanceof ObjectDeleted => ChangeOperation::Delete,
            $event instanceof ObjectErased => ChangeOperation::Erase,
            default => ChangeOperation::Update,
        };
        $fields = array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($event->fields, false));
        $this->connection->executeStatement(
            \sprintf('INSERT INTO %s (seq, object_id, rev, operation, created_at, created_by, fields) VALUES ((SELECT last_change FROM types WHERE id = ?), ?, ?, ?, ?, ?, ?)', TypeTableNames::changes($type->definition->name)),
            [
                $type->id->value,
                $object->id->value,
                $object->revision->value,
                $operation->value,
                RegistryRow::moment($event->authorship),
                ...$type->definition->audited ? [$event->authorship->by->value, json_encode($fields, \JSON_THROW_ON_ERROR)] : [null, null],
            ],
        );
    }

    private static function dataTable(Type $type): string
    {
        return TypeTableNames::data($type->definition->name, $type->version->major);
    }

    private static function partTable(Type $type, StructureField|ListField $field): string
    {
        return TypeTableNames::part($type->definition->name, $type->version->major, $field->name);
    }

    /** @return list<array<string, string|int|bool|null>> */
    private static function entryRows(ListField $field, DataObject $object): array
    {
        $list = $object->content?->valueOf($field->name);
        $rows = [];

        foreach ($list instanceof ListValue ? $list->entries : [] as $position => $entry) {
            $values = $entry instanceof StructureValue ? $entry->values : new FieldValues($field->fields(), new NamedValue($field->of->name, $entry));
            $rows[] = ['parent_id' => $object->id->value, TypeTableNames::POSITION => $position] + self::row($field->fields(), $values);
        }

        return $rows;
    }

    /** @return array<string, string|int|bool|null> without any value when the object has no such structure */
    private static function structureRow(StructureField $field, DataObject $object): array
    {
        $structure = $object->content?->valueOf($field->name);

        return self::row($field->fields, $structure instanceof StructureValue ? $structure->values : null);
    }

    /** @return array<string, string|int|bool|null> */
    private static function row(Fields $fields, ?FieldValues $values): array
    {
        $row = [];

        foreach ($fields as $field) {
            if ($field instanceof SimpleField) {
                $value = $values?->of($field->name);
                $row[$field->name->value] = StoredValue::of($value instanceof SimpleValue ? $value : null);
            }
        }

        return $row;
    }

    /**
     * @param array<string, string|int|bool|null> $row
     *
     * @return array<string, ParameterType>
     */
    private static function types(array $row): array
    {
        return array_map(StoredValue::type(...), $row);
    }

    /**
     * @param array<string, string|int|bool|null> $row
     *
     * @return array<string, string|int|bool|null>
     */
    private function quoted(array $row): array
    {
        return array_combine(array_map($this->connection->quoteSingleIdentifier(...), array_keys($row)), $row);
    }
}
