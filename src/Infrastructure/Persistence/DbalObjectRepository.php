<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\Exception\WriteInterrupted;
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
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Type;
use App\Domain\Types\Value\ReferenceValue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalObjectRepository implements ObjectRepository
{
    private ObjectRows $rows;

    public function __construct(private Connection $connection, private ObjectReader $objects)
    {
        $this->rows = new ObjectRows($connection);
    }

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        /** @var array{deleted: bool|int, erased: bool|int, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string}|false $row */
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT deleted, erased, %s FROM %s WHERE id = ?', implode(', ', RegistryRow::COLUMNS), TypeTableNames::objects($type->definition->name)) . $this->lockClause(false),
            [$id->value],
        );

        if ($row === false) {
            return null;
        }

        $registry = RegistryRow::read($row);
        $content = (bool) $row['deleted'] ? null : $this->objects->read(ObjectQuery::one(VisibleType::everything($type), $id))->last()?->content;

        return new DataObject($id, $registry->revision, $content, $registry->created, $registry->changed, (bool) $row['erased']);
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
            if (!$event instanceof ObjectCreated && TypeTableNames::hasMigrated($type->definition, $type->version->major)) {
                $this->keepMigrated($type, $object->id);
            }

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
        $this->rows->insert(TypeTableNames::objects($type->definition->name), ['id' => $object->id->value] + self::registryRow($type, $object));
        $this->insertContent($type, $object);
    }

    private function bringBack(Type $type, DataObject $object): void
    {
        $this->updateRegistry($type, $object);
        $this->forgetOwner($type, $object);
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

        if (TypeTableNames::hasMigrated($type->definition, $type->version->major)) {
            $this->connection->delete(TypeTableNames::migrated($type->definition->name), ['object_id' => $object->id->value]);
        }

        $this->forgetOwner($type, $object);

        try {
            foreach (new TypeSchema($this->connection)->ofOtherVersions($type->definition->name, $type->version->major) as $table => $key) {
                $this->connection->delete($table, [$key => $object->id->value]);
            }
        } catch (TableNotFoundException $exception) {
            // The former tables are dropped at this moment.
            throw new WriteInterrupted($exception);
        }

        if ($this->connection->createSchemaManager()->tableExists(TypeTableNames::rejected($type->definition->name))) {
            $this->connection->delete(TypeTableNames::rejected($type->definition->name), ['object_id' => $object->id->value]);
        }
    }

    private function forgetOwner(Type $type, DataObject $object): void
    {
        if (TypeTableNames::hasOwners($type->version->major)) {
            $this->connection->delete(TypeTableNames::owners($type->definition->name), ['object_id' => $object->id->value]);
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
        return RegistryRow::write($object) + ($owner instanceof ReferenceValue ? [TypeTableNames::owner($type->version->major) => $owner->id->value] : []);
    }

    private function insertContent(Type $type, DataObject $object): void
    {
        foreach (self::rowsOf($type, $object) as $table => $rows) {
            self::orValuesMet(fn() => $this->rows->insert($table, ...$rows), $type, $object);
        }
    }

    private function change(Type $type, DataObject $object, FieldNames $changed): void
    {
        $id = $object->id->value;
        $this->updateRegistry($type, $object);
        $all = self::rowsOf($type, $object);
        $data = self::dataTable($type);
        $row = array_filter($all[$data][0], static fn(string $name): bool => $name !== 'id' && $changed->has(TypeTableNames::fieldOf($name)), \ARRAY_FILTER_USE_KEY);

        if ($row !== []) {
            self::orValuesMet(fn() => $this->updateRow($data, $row, ['id' => $id]), $type, $object);
        }

        foreach ($type->definition->fields as $field) {
            if (!$changed->has($field->name) || $field instanceof SimpleField) {
                continue;
            }

            $table = self::partTable($type, $field);

            if ($field instanceof StructureField) {
                $this->updateRow($table, array_diff_key($all[$table][0], ['parent_id' => true]), ['parent_id' => $id]);
            } else {
                $this->connection->delete($table, ['parent_id' => $id]);
                $this->rows->insert($table, ...$all[$table]);
            }
        }
    }

    /**
     * The id alone cannot be there already, because the row of the registry was written before.
     *
     * @param \Closure(): void $write
     */
    private static function orValuesMet(\Closure $write, Type $type, DataObject $object): void
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException $exception) {
            throw $object->content === null ? $exception : new ValuesMet($type, $object->id, $object->content);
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

    /** The newest revision is as it was written, and what a migration made of it would be lost with this change. */
    private function keepMigrated(Type $type, ObjectId $id): void
    {
        /** @var array{rev: int|numeric-string, type_major: int|numeric-string}|false $newest */
        $newest = $this->connection->fetchAssociative(\sprintf('SELECT rev, type_major FROM %s WHERE object_id = ? ORDER BY rev DESC LIMIT 1', TypeTableNames::revisions($type->definition->name)), [$id->value]);

        if ($newest === false || (int) $newest['type_major'] === $type->version->major->value) {
            return;
        }

        $content = $this->objects->read(ObjectQuery::one(VisibleType::everything($type), $id))->last()?->content;

        // Of a deleted object there is none.
        if ($content !== null) {
            $this->connection->insert(TypeTableNames::migrated($type->definition->name), [
                'object_id' => $id->value,
                'rev' => $newest['rev'],
                'type_major' => $type->version->major->value,
                'type_minor' => $type->version->minor->value,
                'content' => $content->toJson(),
            ]);
        }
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

    /** @return array<string, list<array<string, string|int|bool|null>>> by the tables */
    private static function rowsOf(Type $type, DataObject $object): array
    {
        return ObjectRows::of($type->definition, $type->version->major, $object->id, $object->content ?? throw new \LogicException('A deleted object has no content.'));
    }

    private static function dataTable(Type $type): string
    {
        return TypeTableNames::data($type->definition->name, $type->version->major);
    }

    private static function partTable(Type $type, Field $field): string
    {
        return TypeTableNames::part($type->definition->name, $type->version->major, $field->name);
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
