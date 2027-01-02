<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Table;

final readonly class PresentForeignKeys
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, bool> the names of the foreign keys, and whether they hold for every row */
    public function of(string $table): array
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? $this->select('k.conrelid = to_regclass(CAST(? AS text))', $table)[$table] ?? []
            : self::in($this->connection->createSchemaManager()->introspectTable($table));
    }

    /** @return array<string, array<string, bool>> those of PostgreSQL by their tables, where no Table says whether one holds */
    public function all(): array
    {
        return $this->select('t.relnamespace = to_regnamespace(CAST(current_schema() AS text))');
    }

    /** @return array<string, bool> */
    public static function in(Table $table): array
    {
        return array_fill_keys(array_keys($table->getForeignKeys()), true);
    }

    /** @return array<string, array<string, bool>> */
    private function select(string $where, string ...$parameters): array
    {
        $keys = [];

        /** @var array{relname: string, conname: string, convalidated: bool} $row */
        foreach ($this->connection->fetchAllAssociative("SELECT t.relname, k.conname, k.convalidated FROM pg_constraint k JOIN pg_class t ON t.oid = k.conrelid WHERE k.contype = 'f' AND " . $where, array_values($parameters)) as $row) {
            $keys[$row['relname']][$row['conname']] = $row['convalidated'];
        }

        return $keys;
    }
}
