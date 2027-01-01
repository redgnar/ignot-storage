<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\FormerOwnerReader;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use App\Domain\Types\TypeRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DbalFormerOwnerReader implements FormerOwnerReader
{
    public function __construct(private Connection $connection, private TypeRepository $types) {}

    public function heldTypes(TypeName $ownerType, ObjectIds $owners): TypeNames
    {
        /** @var list<string> $migrated */
        $migrated = $this->connection->fetchFirstColumn('SELECT name FROM types WHERE active_major > 1');
        $held = [];

        foreach (new TypeNames(...array_map(static fn(string $name): TypeName => new TypeName($name), $migrated)) as $name) {
            $type = $this->types->find($name);

            if ($type !== null && \count($this->dependents($type, $ownerType, $owners, 1)) > 0) {
                new TypeGate($this->connection)->enter($name);
                $held[] = $name;
            }
        }

        return new TypeNames(...$held);
    }

    public function dependents(Type $type, TypeName $ownerType, ObjectIds $owners, int $limit): ObjectIds
    {
        if (!TypeTableNames::hasMigrated($type->definition, $type->version->major)) {
            return new ObjectIds();
        }

        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            \sprintf('SELECT object_id FROM %s WHERE owner_id IN (?) AND owner_type = ? ORDER BY object_id LIMIT %d', TypeTableNames::owners($type->definition->name), $limit),
            [array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($owners)), $ownerType->value],
            [ArrayParameterType::STRING],
        );

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids));
    }
}
