<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class PresentForeignKeys
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, bool> the names of the foreign keys, and whether they hold for every row */
    public function of(string $table): array
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            /** @var array<string, bool> $keys */
            $keys = $this->connection->fetchAllKeyValue("SELECT conname, convalidated FROM pg_constraint WHERE contype = 'f' AND conrelid = to_regclass(CAST(? AS text))", [$table]);

            return $keys;
        }

        return array_fill_keys(array_keys($this->connection->createSchemaManager()->introspectTable($table)->getForeignKeys()), true);
    }
}
