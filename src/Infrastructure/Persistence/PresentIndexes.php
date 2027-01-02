<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Table;

final readonly class PresentIndexes
{
    private const string SELECT = <<<'SQL'
        SELECT t.relname AS of_table, c.relname, string_agg(a.attname, ',' ORDER BY k.place) AS columns, i.indisvalid
        FROM pg_index i
        JOIN pg_class t ON t.oid = i.indrelid
        JOIN pg_class c ON c.oid = i.indexrelid
        CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k (number, place)
        JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.number
        WHERE %s
        GROUP BY t.relname, c.relname, i.indisvalid
        SQL;

    public function __construct(private Connection $connection) {}

    /** @return array<string, array{string, bool}> the columns of each index of the store by its name, and whether it can be used */
    public function of(string $table): array
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $this->select('i.indrelid = to_regclass(CAST(? AS text))', $table)[$table] ?? [];
        }

        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // While an ALTER TABLE ends, MariaDB does not list the table. It waits for a transaction that has read it.
            $this->connection->fetchOne(\sprintf('SELECT 1 FROM %s LIMIT 1', $this->connection->quoteSingleIdentifier($table)));
        }

        return self::in($this->connection->createSchemaManager()->introspectTable($table));
    }

    /** @return array<string, array<string, array{string, bool}>> those of PostgreSQL by their tables, where no Table says whether one can be used */
    public function all(): array
    {
        return $this->select('t.relnamespace = to_regnamespace(CAST(current_schema() AS text))');
    }

    /** @return array<string, array{string, bool}> */
    public static function in(Table $table): array
    {
        $indexes = [];

        foreach ($table->getIndexes() as $index) {
            $indexes[$index->getName()] = [implode(',', $index->getUnquotedColumns()), true];
        }

        return array_filter($indexes, TypeTableNames::isAnIndex(...), \ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, array<string, array{string, bool}>> */
    private function select(string $where, string ...$parameters): array
    {
        $indexes = [];

        /** @var array{of_table: string, relname: string, columns: string, indisvalid: bool} $row */
        foreach ($this->connection->fetchAllAssociative(\sprintf(self::SELECT, $where), array_values($parameters)) as $row) {
            if (TypeTableNames::isAnIndex($row['relname'])) {
                $indexes[$row['of_table']][$row['relname']] = [$row['columns'], $row['indisvalid']];
            }
        }

        return $indexes;
    }
}
