<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\AuditedOperation;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Event\ObjectWritten;
use App\Domain\Objects\Event\RevisionKept;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\ObjectRevision;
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
            $type->definition->versioned && $this->isKept($type, $id, $object->revision),
        );
    }

    public function save(Type $type, DataObject $object): void
    {
        $written = null;

        foreach ($object->releaseEvents() as $event) {
            match (true) {
                $event instanceof ObjectCreated => $this->insert($type, $object),
                $event instanceof ObjectWritten => $this->update($type, $object),
                $event instanceof RevisionKept => $this->keep($type, $object->id, $event->revision),
                default => throw new \LogicException(\sprintf('Nothing is written for %s.', $event::class)),
            };
            $written = $event instanceof ObjectWritten ? $event : $written;
        }

        if ($written !== null) {
            $this->recordChange($type, $object, $written);
        }
    }

    private function isKept(Type $type, ObjectId $id, RevisionNumber $revision): bool
    {
        return $this->connection->fetchOne(
            \sprintf('SELECT 1 FROM %s WHERE object_id = ? AND rev = ?', TypeTableNames::revisions($type->definition->name)),
            [$id->value, $revision->value],
        ) !== false;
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

    private function keep(Type $type, ObjectId $id, ObjectRevision $revision): void
    {
        $this->connection->insert(TypeTableNames::revisions($type->definition->name), [
            'object_id' => $id->value,
            'rev' => $revision->number->value,
            'type_major' => $type->version->major->value,
            'type_minor' => $type->version->minor->value,
            'content' => $revision->content->toJson(),
            'created_at' => RegistryRow::moment($revision->authorship),
            'created_by' => $revision->authorship->by->value,
            'restored_rev' => $revision->restoredFrom?->value,
        ]);
    }

    /** Last in the transaction: from here on, every other write to the type waits. */
    private function recordChange(Type $type, DataObject $object, ObjectWritten $written): void
    {
        $this->connection->executeStatement('UPDATE types SET last_change = last_change + 1 WHERE id = ?', [$type->id->value]);
        $change = [
            'seq' => $this->connection->fetchOne('SELECT last_change FROM types WHERE id = ?', [$type->id->value]),
            'object_id' => $object->id->value,
            'created_at' => RegistryRow::moment($written->authorship),
        ];
        $operation = match (true) {
            $written instanceof ObjectCreated => AuditedOperation::Create,
            $written instanceof ObjectRestored => AuditedOperation::Restore,
            default => AuditedOperation::Update,
        };
        // Whoever follows the changes has nothing different to do after a restore.
        $this->connection->insert(TypeTableNames::changes($type->definition->name), $change + ['operation' => ($operation === AuditedOperation::Create ? ChangeOperation::Create : ChangeOperation::Update)->value]);

        if ($type->definition->audited) {
            $this->connection->insert(TypeTableNames::audit($type->definition->name), $change + [
                'rev' => $object->revision->value,
                'operation' => $operation->value,
                'fields' => json_encode(array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($written->fields, false)), \JSON_THROW_ON_ERROR),
                'created_by' => $written->authorship->by->value,
            ]);
        }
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
