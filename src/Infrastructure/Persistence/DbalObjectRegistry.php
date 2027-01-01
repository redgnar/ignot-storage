<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\ObjectPresence;
use App\Application\Objects\Port\ObjectRegistry;
use App\Domain\Objects\ObjectId;
use Doctrine\DBAL\Connection;

final readonly class DbalObjectRegistry implements ObjectRegistry
{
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
}
