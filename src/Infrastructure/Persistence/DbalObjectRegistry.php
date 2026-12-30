<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ObjectPresence;
use App\Application\Objects\Port\ObjectRegistry;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;

final readonly class DbalObjectRegistry implements ObjectRegistry
{
    public function __construct(private Connection $connection) {}

    public function presence(Type $type, ObjectId $id): ObjectPresence
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT deleted FROM %s WHERE id = ?', TypeTableNames::objects($type->definition->name)), [$id->value]);

        return match (true) {
            $row === false => ObjectPresence::Never,
            (bool) $row['deleted'] => ObjectPresence::Deleted,
            default => ObjectPresence::There,
        };
    }
}
