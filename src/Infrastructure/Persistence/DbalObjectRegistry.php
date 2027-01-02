<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\ObjectPresence;
use App\Application\Objects\Port\ObjectRegistry;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DbalObjectRegistry implements ObjectRegistry
{
    private const int AT_ONCE = 10_000;

    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler) {}

    public function presence(VisibleType $type, ObjectId $id): ObjectPresence
    {
        $select = $this->connection->createQueryBuilder()->select('o.deleted')->from(TypeTableNames::objects($type->type->definition->name), 'o');
        $select->where('o.id = ' . $select->createNamedParameter($id->value));
        $row = FormerColumn::mayBeGone(fn(): mixed => $this->compiler->within($select, $type, 'o.id')->fetchAssociative());

        return match (true) {
            $row === false => ObjectPresence::Never,
            (bool) $row['deleted'] => ObjectPresence::Deleted,
            default => ObjectPresence::There,
        };
    }

    public function visible(VisibleType $type, ObjectIds $ids): ObjectIds
    {
        $visible = [];

        foreach (array_chunk(array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($ids, false)), self::AT_ONCE) as $some) {
            $select = $this->connection->createQueryBuilder()->select('o.id')->from(TypeTableNames::objects($type->type->definition->name), 'o');
            $select->where('o.id IN (' . $select->createNamedParameter($some, ArrayParameterType::STRING) . ')')->andWhere('NOT o.deleted');
            /** @var list<string> $found */
            $found = $this->compiler->within($select, $type, 'o.id')->fetchFirstColumn();
            array_push($visible, ...$found);
        }

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $visible));
    }
}
