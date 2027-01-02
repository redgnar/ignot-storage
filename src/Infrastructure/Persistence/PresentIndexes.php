<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class PresentIndexes
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, array{string, bool}> the columns of each index of the store by its name, and whether it can be used */
    public function of(string $table): array
    {
        $indexes = [];

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $sql = <<<'SQL'
                SELECT c.relname, string_agg(a.attname, ',' ORDER BY k.place) AS columns, i.indisvalid
                FROM pg_index i
                JOIN pg_class c ON c.oid = i.indexrelid
                CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k (number, place)
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.number
                WHERE i.indrelid = to_regclass(CAST(? AS text))
                GROUP BY c.relname, i.indisvalid
                SQL;
            /** @var array{relname: string, columns: string, indisvalid: bool} $row */
            foreach ($this->connection->fetchAllAssociative($sql, [$table]) as $row) {
                $indexes[$row['relname']] = [$row['columns'], $row['indisvalid']];
            }
        } else {
            if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                // While an ALTER TABLE ends, MariaDB does not list the table. It waits for a transaction that has read it.
                $this->connection->fetchOne(\sprintf('SELECT 1 FROM %s LIMIT 1', $this->connection->quoteSingleIdentifier($table)));
            }

            foreach ($this->connection->createSchemaManager()->introspectTable($table)->getIndexes() as $index) {
                $indexes[$index->getName()] = [implode(',', $index->getUnquotedColumns()), true];
            }
        }

        return array_filter($indexes, TypeTableNames::isAnIndex(...), \ARRAY_FILTER_USE_KEY);
    }
}
