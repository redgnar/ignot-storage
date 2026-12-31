<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\AuditEntries;
use App\Application\Objects\AuditEntry;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\Port\AuditReader;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use Doctrine\DBAL\Connection;

final readonly class DbalAuditReader implements AuditReader
{
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler) {}

    public function list(VisibleType $type, ObjectId $id, PageSize $size, ?ChangeNumber $before): AuditEntries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('seq', 'operation', 'rev', 'fields', 'created_at', 'created_by')
            ->from(TypeTableNames::changes($type->type->definition->name), 'c')
            ->where('c.object_id = :id')
            ->setParameter('id', $id->value)
            ->orderBy('seq', 'DESC')
            ->setMaxResults($size->value + 1);

        if ($before !== null) {
            $query->andWhere('seq < :before')->setParameter('before', $before->value);
        }

        /** @var list<array{seq: int|numeric-string, operation: string, rev: int|numeric-string, fields: string, created_at: string, created_by: ?string}> $rows */
        $rows = $this->compiler->within($query, $type, 'c.object_id')->fetchAllAssociative();

        $shown = array_map(static fn(Field $field): string => $field->name->value, iterator_to_array($type->type->definition->fields));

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
                self::fields($row['fields'], $shown),
            );
        }

        return new AuditEntries(...$entries);
    }

    /** @param array<string> $shown */
    private static function fields(string $json, array $shown): FieldNames
    {
        /** @var list<string> $names */
        $names = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return new FieldNames(...array_map(static fn(string $name): FieldName => new FieldName($name), array_values(array_intersect($names, $shown))));
    }
}
