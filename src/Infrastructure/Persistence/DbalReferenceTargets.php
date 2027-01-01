<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\ReferenceTargets;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalReferenceTargets implements ReferenceTargets
{
    private const int AT_ONCE = 10_000;

    public function __construct(private Connection $connection) {}

    public function hold(TypeName $type, ObjectIds $ids): ObjectIds
    {
        $platform = $this->connection->getDatabasePlatform();
        // On PostgreSQL the target can still be changed. MariaDB has no such lock.
        return $this->read($type, $ids, match (true) {
            $platform instanceof PostgreSQLPlatform => ' FOR KEY SHARE',
            $platform instanceof SQLitePlatform => '',
            default => ' LOCK IN SHARE MODE',
        });
    }

    public function there(TypeName $type, ObjectIds $ids): ObjectIds
    {
        return $this->read($type, $ids, '');
    }

    private function read(TypeName $type, ObjectIds $ids, string $lock): ObjectIds
    {
        $there = [];

        foreach (array_chunk(array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($ids)), self::AT_ONCE) as $some) {
            /** @var list<string> $found */
            $found = $this->connection->fetchFirstColumn(
                \sprintf('SELECT id FROM %s WHERE id IN (?) AND NOT deleted ORDER BY id', TypeTableNames::lockable($type, $this->connection->getDatabasePlatform())) . $lock,
                [$some],
                [ArrayParameterType::STRING],
            );
            array_push($there, ...$found);
        }

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $there));
    }
}
