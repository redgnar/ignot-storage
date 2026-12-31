<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\FailedObject;
use App\Application\Migrations\FailedObjects;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\PageSize;
use App\Domain\Migrations\Migration;
use App\Domain\Objects\ObjectId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

final readonly class DbalFailedObjectStore implements FailedObjectStore
{
    public function __construct(private Connection $connection) {}

    public function startOver(Migration $migration): void
    {
        $name = TypeTableNames::rejected($migration->type);
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $name);
        $table = new Schema()->createTable($name);
        $table->addColumn('object_id', 'guid');
        $table->addColumn('migration_id', 'guid');
        $table->addColumn('findings', 'text');
        $table->setPrimaryKey(['object_id']);

        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function add(Migration $migration, FailedObjects $objects): void
    {
        $rows = [];

        foreach ($objects as $object) {
            $findings = array_map(static fn(MappingError $one): array => ['pointer' => $one->pointer->toString(), 'code' => $one->code, 'message' => $one->message], $object->findings->errors);
            $rows[] = ['object_id' => $object->id->value, 'migration_id' => $migration->id->value, 'findings' => json_encode($findings, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE)];
        }

        new ObjectRows($this->connection)->insert(TypeTableNames::rejected($migration->type), ...$rows);
    }

    public function page(Migration $migration, PageSize $size, ?ObjectId $after): FailedObjects
    {
        $table = TypeTableNames::rejected($migration->type);

        // It is not there before the first migration of the type has begun.
        if (!$this->connection->createSchemaManager()->tableExists($table)) {
            return new FailedObjects();
        }

        /** @var list<array{object_id: string, findings: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT object_id, findings FROM %s WHERE migration_id = ?%s ORDER BY object_id LIMIT %d', $table, $after === null ? '' : ' AND object_id > ?', $size->value + 1),
            [$migration->id->value, ...$after === null ? [] : [$after->value]],
        );

        return new FailedObjects(...array_map(static fn(array $row): FailedObject => new FailedObject(new ObjectId($row['object_id']), self::findings($row['findings'])), $rows));
    }

    private static function findings(string $json): ErrorReport
    {
        /** @var list<array{pointer: string, code: string, message: string}> $findings */
        $findings = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return ErrorReport::of(...array_map(static fn(array $one): MappingError => new MappingError(JsonPointer::fromString($one['pointer']), $one['code'], $one['message']), $findings));
    }
}
