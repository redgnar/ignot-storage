<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\AuditEntries;
use App\Application\Objects\AuditEntry;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\Port\AuditReader;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;

final readonly class DbalAuditReader implements AuditReader
{
    public function __construct(private Connection $connection) {}

    public function list(Type $type, ObjectId $id, PageSize $size, ?ChangeNumber $before): AuditEntries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('seq', 'operation', 'rev', 'fields', 'created_at', 'created_by')
            ->from(TypeTableNames::changes($type->definition->name))
            ->where('object_id = :id')
            ->setParameter('id', $id->value)
            ->orderBy('seq', 'DESC')
            ->setMaxResults($size->value + 1);

        if ($before !== null) {
            $query->andWhere('seq < :before')->setParameter('before', $before->value);
        }

        /** @var list<array{seq: int|numeric-string, operation: string, rev: int|numeric-string, fields: string, created_at: string, created_by: ?string}> $rows */
        $rows = $query->fetchAllAssociative();

        $entries = [];

        foreach ($rows as $row) {
            // Nobody kept who made it, nor any before it: the type was not audited yet.
            if ($row['created_by'] === null) {
                break;
            }

            $entries[] = new AuditEntry(
                new ChangeNumber((int) $row['seq']),
                ChangeOperation::from($row['operation']),
                new RevisionNumber((int) $row['rev']),
                RegistryRow::authorship($row['created_by'], $row['created_at']),
                self::fields($row['fields']),
            );
        }

        return new AuditEntries(...$entries);
    }

    private static function fields(string $json): FieldNames
    {
        /** @var list<string> $names */
        $names = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new FieldNames(...array_map(static fn(string $name): FieldName => new FieldName($name), $names));
    }
}
