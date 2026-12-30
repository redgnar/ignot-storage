<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalObjectRepository implements ObjectRepository
{
    public function __construct(private Connection $connection, private ObjectReader $objects) {}

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        $lock = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $locked = $this->connection->fetchOne(\sprintf('SELECT id FROM %s WHERE id = ?', TypeTableNames::objects($type->definition->name)) . $lock, [$id->value]);
        // One created since then would be read without its lock.
        $object = $locked === false ? null : $this->objects->read(ObjectQuery::one($type, $id))->last();

        return $object === null ? null : new DataObject(
            $object->id,
            $object->revision,
            $object->content,
            $object->created,
            $object->changed,
        );
    }

    public function save(Type $type, DataObject $object): void
    {
        foreach ($object->releaseEvents() as $event) {
            match (true) {
                $event instanceof ObjectCreated => $this->insert($type, $object),
                $event instanceof ObjectChanged, $event instanceof ObjectRestored => $this->update($type, $object),
                default => throw new \LogicException(\sprintf('Nothing is written for %s.', $event::class)),
            };

            if ($type->definition->versioned) {
                $this->keepRevision($type, $object, $event instanceof ObjectRestored ? $event->from : null);
            }

            $this->recordChange($type, $object, $event);
        }
    }

    private function insert(Type $type, DataObject $object): void
    {
        $id = ['id' => $object->id->value];
        $this->connection->insert(TypeTableNames::objects($type->definition->name), $id + RegistryRow::write($object));
        $row = $this->quoted($id + self::dataRow($type, $object));
        $this->connection->insert(self::dataTable($type), $row, self::types($row));
    }

    private function update(Type $type, DataObject $object): void
    {
        $id = ['id' => $object->id->value];
        $this->connection->update(TypeTableNames::objects($type->definition->name), RegistryRow::write($object), $id);
        $row = $this->quoted(self::dataRow($type, $object));
        $this->connection->update(self::dataTable($type), $row, $id, self::types($row));
    }

    private function keepRevision(Type $type, DataObject $object, ?RevisionNumber $restoredFrom): void
    {
        $this->connection->insert(TypeTableNames::revisions($type->definition->name), [
            'object_id' => $object->id->value,
            'rev' => $object->revision->value,
            'type_major' => $type->version->major->value,
            'type_minor' => $type->version->minor->value,
            'content' => $object->content->toJson(),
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

    /** @return array<string, string|int|bool|null> */
    private static function dataRow(Type $type, DataObject $object): array
    {
        $row = [];

        foreach ($type->definition->fields as $field) {
            $row[$field->name->value] = StoredValue::of($object->content->valueOf($field->name));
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
