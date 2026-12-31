<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Objects\PointingFields;
use App\Application\Objects\Port\ReferrerReader;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DbalReferrerReader implements ReferrerReader
{
    public function __construct(private Connection $connection, private TypeRepository $types) {}

    public function fields(TypeName $target): PointingFields
    {
        return $this->fieldsOf($target, $this->pointingTypes($target));
    }

    public function heldFields(TypeName $target): PointingFields
    {
        $types = $this->pointingTypes($target);
        $gate = new TypeGate($this->connection);

        foreach ($types as $type) {
            $gate->enter($type);
        }

        return $this->fieldsOf($target, $types);
    }

    /** @return list<TypeName> in one order, whoever asks */
    private function pointingTypes(TypeName $target): array
    {
        /** @var list<string> $names */
        $names = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT s.name FROM type_references r JOIN types s ON s.id = r.type_id JOIN types t ON t.id = r.target_id WHERE t.name = ? ORDER BY s.name',
            [$target->value],
        );

        return array_map(static fn(string $name): TypeName => new TypeName($name), $names);
    }

    /** @param list<TypeName> $pointing */
    private function fieldsOf(TypeName $target, array $pointing): PointingFields
    {
        $fields = [];

        foreach ($pointing as $name) {
            $type = $this->types->find($name);

            if ($type?->isActive() !== true) {
                continue;
            }

            foreach (LocatedField::all($type->definition->fields) as $located) {
                if ($located->field instanceof ReferenceField && $located->field->to->value === $target->value) {
                    $fields[] = new PointingField($type, $located, $located->field->onDelete);
                }
            }
        }

        return new PointingFields(...$fields);
    }

    public function pointing(PointingField $field, ObjectIds $targets, int $limit): ObjectIds
    {
        $type = $field->type;
        $part = $field->field->part;
        $key = $part === null ? 'id' : 'parent_id';
        $table = $part === null
            ? TypeTableNames::data($type->definition->name, $type->version->major)
            : TypeTableNames::part($type->definition->name, $type->version->major, $part->name);

        return $this->ids(
            \sprintf('SELECT DISTINCT %s FROM %s WHERE %s IN (?) ORDER BY %1$s LIMIT %d', $key, $table, $this->connection->quoteSingleIdentifier($field->field->field->name->value), $limit),
            $targets,
        );
    }

    public function dependents(PointingField $field, ObjectIds $owners, bool $deletedToo, int $limit): ObjectIds
    {
        return $this->ids(
            \sprintf('SELECT id FROM %s WHERE %s IN (?) AND NOT %s ORDER BY id LIMIT %d', TypeTableNames::objects($field->type->definition->name), TypeTableNames::owner($field->type->version->major), $deletedToo ? 'erased' : 'deleted', $limit),
            $owners,
        );
    }

    private function ids(string $sql, ObjectIds $among): ObjectIds
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            $sql,
            [array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($among))],
            [ArrayParameterType::STRING],
        );

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids));
    }
}
