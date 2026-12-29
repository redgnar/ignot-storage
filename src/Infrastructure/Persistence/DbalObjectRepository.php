<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalObjectRepository implements ObjectRepository
{
    private const string MOMENT = 'Y-m-d H:i:s';

    public function __construct(private Connection $connection) {}

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        $lock = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        /** @var array{rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string}|false $row */
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT rev, created_at, created_by, updated_at, updated_by FROM %s WHERE id = ?', TypeTableNames::objects($type->definition->name)) . $lock,
            [$id->value],
        );

        return $row === false ? null : new DataObject(
            $id,
            new RevisionNumber((int) $row['rev']),
            $this->content($type, $id),
            self::authorship($row['created_by'], $row['created_at']),
            self::authorship($row['updated_by'], $row['updated_at']),
        );
    }

    public function add(Type $type, DataObject $object): void
    {
        $id = ['id' => $object->id->value];
        $this->connection->insert(TypeTableNames::objects($type->definition->name), $id + self::registryRow($object) + [
            'created_at' => self::moment($object->created),
            'created_by' => $object->created->by->value,
        ]);
        $row = $this->quoted($id + self::dataRow($type, $object));
        $this->connection->insert(self::dataTable($type), $row, self::types($row));
        $this->recordChange($type, $object, 'create');
    }

    public function update(Type $type, DataObject $object): void
    {
        $id = ['id' => $object->id->value];
        $this->connection->update(TypeTableNames::objects($type->definition->name), self::registryRow($object), $id);
        $row = $this->quoted(self::dataRow($type, $object));
        $this->connection->update(self::dataTable($type), $row, $id, self::types($row));
        $this->recordChange($type, $object, 'update');
    }

    /** Last in the transaction: from here on, every other write to the type waits. */
    private function recordChange(Type $type, DataObject $object, string $operation): void
    {
        $this->connection->executeStatement('UPDATE types SET last_change = last_change + 1 WHERE id = ?', [$type->id->value]);
        $this->connection->insert(TypeTableNames::changes($type->definition->name), [
            'seq' => $this->connection->fetchOne('SELECT last_change FROM types WHERE id = ?', [$type->id->value]),
            'object_id' => $object->id->value,
            'operation' => $operation,
            'created_at' => self::moment($object->changed),
        ]);
    }

    private function content(Type $type, ObjectId $id): ObjectContent
    {
        /** @var array<string, string|int|float|bool|null>|false $row */
        $row = $this->connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE id = ?', self::dataTable($type)), [$id->value]);
        $document = [];

        foreach ($type->definition->fields as $field) {
            $stored = $row[$field->name->value] ?? null;
            $document[$field->name->value] = $stored === null ? null : StoredValue::toJson($field, $stored);
        }

        try {
            return ObjectContentParser::parse($type->definition->fields, json_encode($document, \JSON_THROW_ON_ERROR));
        } catch (ObjectNotValid $exception) {
            throw new \LogicException(\sprintf('The stored object "%s" is not valid.', $id->value), previous: $exception);
        }
    }

    private static function dataTable(Type $type): string
    {
        return TypeTableNames::data($type->definition->name, $type->version->major);
    }

    /** @return array<string, string|int> */
    private static function registryRow(DataObject $object): array
    {
        return [
            'rev' => $object->revision->value,
            'updated_at' => self::moment($object->changed),
            'updated_by' => $object->changed->by->value,
        ];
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
        return array_map(static fn(string|int|bool|null $value): ParameterType => match (true) {
            \is_int($value) => ParameterType::INTEGER,
            \is_bool($value) => ParameterType::BOOLEAN,
            default => ParameterType::STRING,
        }, $row);
    }

    private static function moment(Authorship $authorship): string
    {
        return $authorship->at->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT);
    }

    private static function authorship(string $by, string $at): Authorship
    {
        return new Authorship(new CallerIdentity($by), new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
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
