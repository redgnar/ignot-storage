<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\DeletionChange;
use App\Application\Objects\DeletionChanges;
use App\Application\Objects\DeletionId;
use App\Application\Objects\PastChange;
use App\Application\Objects\PastChanges;
use App\Application\Objects\PastDeletion;
use App\Application\Objects\Port\DeletionMemory;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use App\Domain\Types\TypeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Component\Uid\Uuid;

final readonly class DbalDeletionMemory implements DeletionMemory
{
    public function __construct(private Connection $connection, private TypeRepository $types) {}

    public function nextId(): DeletionId
    {
        return new DeletionId(Uuid::v7()->toRfc4122());
    }

    public function remember(DeletionChanges $changes): void
    {
        $types = $rows = [];

        foreach ($changes as $change) {
            $types[$change->deletion->value][$change->key->type->value] = true;
        }

        foreach ($changes as $change) {
            $names = array_keys($types[$change->deletion->value]);
            sort($names, \SORT_STRING);
            $rows[$change->key->type->value][] = [
                'object_id' => $change->key->id->value,
                'rev' => $change->revision->value,
                'deletion_id' => $change->deletion->value,
                'owner_type' => $change->owner?->type->value,
                'owner_id' => $change->owner?->id->value,
                'types' => $change->isDeleted ? json_encode($names, \JSON_THROW_ON_ERROR) : null,
            ];
        }

        ksort($rows, \SORT_STRING);

        foreach ($rows as $name => $some) {
            new ObjectRows($this->connection)->insert(TypeTableNames::deletions(new TypeName($name)), ...$some);
        }
    }

    public function last(Type $type, ObjectId $id): ?PastDeletion
    {
        /** @var array{deletion_id: string, rev: int|numeric-string, types: string}|false $row */
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT deletion_id, rev, types FROM %s WHERE object_id = ? AND types IS NOT NULL ORDER BY rev DESC LIMIT 1', TypeTableNames::deletions($type->definition->name)),
            [$id->value],
        );

        if ($row === false) {
            return null;
        }

        /** @var list<string> $names */
        $names = json_decode($row['types'], flags: \JSON_THROW_ON_ERROR);

        return new PastDeletion(new DeletionId($row['deletion_id']), new RevisionNumber((int) $row['rev']), new TypeNames(...array_map(static fn(string $name): TypeName => new TypeName($name), $names)));
    }

    public function changes(PastDeletion $deletion): PastChanges
    {
        $changes = [];
        $length = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? 'LENGTH(CAST(r.content AS BLOB))' : 'OCTET_LENGTH(r.content)';

        foreach ($deletion->types as $name) {
            $isVersioned = $this->types->find($name)?->definition->versioned === true;
            $sql = \sprintf(
                'SELECT d.object_id, d.rev, d.owner_type, d.owner_id, d.types, o.rev AS now, o.deleted, o.erased, %s AS bytes FROM %s d JOIN %s o ON o.id = d.object_id %s WHERE d.deletion_id = ? ORDER BY d.object_id',
                $isVersioned ? $length : 'NULL',
                TypeTableNames::deletions($name),
                TypeTableNames::objects($name),
                $isVersioned ? \sprintf('LEFT JOIN %s r ON r.object_id = d.object_id AND r.rev = d.rev - 1', TypeTableNames::revisions($name)) : '',
            );

            /** @var array{object_id: string, rev: int|numeric-string, owner_type: string|null, owner_id: string|null, types: string|null, now: int|numeric-string, deleted: bool|int, erased: bool|int, bytes: int|numeric-string|null} $row */
            foreach ($this->connection->fetchAllAssociative($sql, [$deletion->id->value]) as $row) {
                $changes[] = new PastChange(
                    new DeletionChange(
                        $deletion->id,
                        new ObjectKey($name, new ObjectId($row['object_id'])),
                        new RevisionNumber((int) $row['rev']),
                        $row['types'] !== null,
                        $row['owner_type'] === null || $row['owner_id'] === null ? null : new ObjectKey(new TypeName($row['owner_type']), new ObjectId($row['owner_id'])),
                    ),
                    new RevisionNumber((int) $row['now']),
                    (bool) $row['deleted'],
                    (bool) $row['erased'],
                    $row['bytes'] === null ? null : (int) $row['bytes'],
                );
            }
        }

        return new PastChanges(...$changes);
    }
}
