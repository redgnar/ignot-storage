<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Event\RevisionKept;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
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
        $change = null;

        foreach ($object->releaseEvents() as $event) {
            match (true) {
                $event instanceof ObjectCreated => $this->insert($type, $object),
                $event instanceof ObjectChanged, $event instanceof ObjectRestored => $this->update($type, $object),
                $event instanceof RevisionKept => $this->keep($type, $object->id, $event->revision),
                default => throw new \LogicException(\sprintf('Nothing is written for %s.', $event::class)),
            };
            $change = $event instanceof RevisionKept ? $change : $event;
        }

        if ($change !== null) {
            $this->recordChange($type, $object, match (true) {
                $change instanceof ObjectCreated => 'create',
                $change instanceof ObjectRestored => 'restore',
                default => 'update',
            });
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
    private function recordChange(Type $type, DataObject $object, string $operation): void
    {
        $this->connection->executeStatement('UPDATE types SET last_change = last_change + 1 WHERE id = ?', [$type->id->value]);
        $this->connection->executeStatement(
            \sprintf('INSERT INTO %s (seq, object_id, rev, operation, created_at) VALUES ((SELECT last_change FROM types WHERE id = ?), ?, ?, ?, ?)', TypeTableNames::changes($type->definition->name)),
            [$type->id->value, $object->id->value, $object->revision->value, $operation, RegistryRow::moment($object->changed)],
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
