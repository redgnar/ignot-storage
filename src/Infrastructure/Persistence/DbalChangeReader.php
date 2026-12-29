<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ChangeOperation;
use App\Application\Objects\ObjectChange;
use App\Application\Objects\ObjectChanges;
use App\Application\Objects\Port\ChangeReader;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;

final readonly class DbalChangeReader implements ChangeReader
{
    public function __construct(private Connection $connection) {}

    /** @phpstan-impure */
    public function newest(Type $type): ?ChangeNumber
    {
        /** @var int|numeric-string $number */
        $number = $this->connection->fetchOne('SELECT last_change FROM types WHERE id = ?', [$type->id->value]);

        return (int) $number === 0 ? null : new ChangeNumber((int) $number);
    }

    public function list(Type $type, PageSize $size, ?ChangeNumber $after): ObjectChanges
    {
        /** @var list<array{seq: int|numeric-string, operation: string, object_id: string, rev: int|numeric-string, created_at: string}> $rows */
        $rows = $this->connection->createQueryBuilder()
            ->select('seq', 'operation', 'object_id', 'rev', 'created_at')
            ->from(TypeTableNames::changes($type->definition->name))
            ->where('seq > :after')
            ->setParameter('after', $after->value ?? 0)
            ->orderBy('seq')
            ->setMaxResults($size->value + 1)
            ->fetchAllAssociative();

        return new ObjectChanges(...array_map(
            static fn(array $row): ObjectChange => new ObjectChange(
                new ChangeNumber((int) $row['seq']),
                ChangeOperation::from($row['operation']),
                new ObjectId($row['object_id']),
                new RevisionNumber((int) $row['rev']),
                new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
            ),
            $rows,
        ));
    }
}
