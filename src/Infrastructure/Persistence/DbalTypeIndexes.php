<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeIndexes;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalTypeIndexes implements TypeIndexes
{
    /** In seconds. While MariaDB waits for the table, every other query of it waits too. */
    private const int WAIT = 5;

    /** MariaDB has no more on a table, and one of them is the primary key. */
    private const int MOST = 63;

    private TypeSchema $schema;

    public function __construct(private Connection $connection)
    {
        $this->schema = new TypeSchema($connection);
    }

    public function build(TypeDefinition $definition, MajorVersion $major): void
    {
        foreach ($this->wanted($definition, $major) as $table => $wanted) {
            $present = $this->present($table);

            foreach ($present as $name => [, $usable]) {
                if (!$usable) {
                    $this->drop($table, $name);
                    unset($present[$name]);
                }
            }

            $missing = array_diff_key($wanted, array_flip(array_column($present, 0)));

            if (\count($present) + \count($missing) > self::MOST) {
                $present = $this->dropUnwanted($table, $present, $wanted);
            }

            foreach ($missing as $columns => $name) {
                $name = $this->freeName($table, $name, $present);
                $this->create($table, $name, $columns);
                $present[$name] = [$columns, true];
            }

            if ($missing !== []) {
                TableStatistics::renew($this->connection, $table);
            }
        }
    }

    /**
     * Builds one of a table nobody writes, faster than build() does it beside others.
     *
     * @return bool false when none is missing
     */
    public function buildNext(TypeDefinition $definition, MajorVersion $major): bool
    {
        foreach ($this->wanted($definition, $major) as $table => $wanted) {
            $present = $this->present($table);

            foreach (array_diff_key($wanted, array_flip(array_column($present, 0))) as $columns => $name) {
                $this->connection->executeStatement(\sprintf('CREATE INDEX %s', $this->definition($table, $this->freeName($table, $name, $present), $columns)));

                return true;
            }
        }

        return false;
    }

    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
    {
        foreach ($this->wanted($definition, $major) as $table => $wanted) {
            $this->dropUnwanted($table, $this->present($table), $wanted);
        }
    }

    /**
     * @param array<string, array{string, bool}> $present
     * @param array<string, string> $wanted
     *
     * @return array<string, array{string, bool}> those that stay
     */
    private function dropUnwanted(string $table, array $present, array $wanted): array
    {
        $staying = array_filter($present, static fn(array $index): bool => isset($wanted[$index[0]]));

        foreach (array_keys(array_diff_key($present, $staying)) as $name) {
            $this->drop($table, $name);
        }

        return $staying;
    }

    private function create(string $table, string $name, string $columns): void
    {
        $on = $this->definition($table, $name, $columns);

        $this->connection->executeStatement(match (true) {
            $this->isPostgreSql() => 'CREATE INDEX CONCURRENTLY ' . $on,
            // Without the last words it would lock the table where it cannot do without, and not say so.
            $this->isMariaDb() => \sprintf('SET STATEMENT lock_wait_timeout = %d FOR CREATE INDEX %s ALGORITHM = INPLACE LOCK = NONE', self::WAIT, $on),
            default => 'CREATE INDEX ' . $on,
        });
    }

    private function definition(string $table, string $name, string $columns): string
    {
        return \sprintf('%s ON %s (%s)', $this->connection->quoteSingleIdentifier($name), $this->connection->quoteSingleIdentifier($table), implode(', ', array_map($this->connection->quoteSingleIdentifier(...), explode(',', $columns))));
    }

    /**
     * Its number may be taken by that of another field.
     *
     * @param array<string, array{string, bool}> $present
     */
    private function freeName(string $table, string $name, array $present): string
    {
        for ($number = 1; !TypeTableNames::isOfALookup($name) && isset($present[$name = TypeTableNames::index($table, $number)]); ++$number);

        return $name;
    }

    private function drop(string $table, string $name): void
    {
        $name = $this->connection->quoteSingleIdentifier($name);

        $this->connection->executeStatement(match (true) {
            $this->isPostgreSql() => 'DROP INDEX CONCURRENTLY ' . $name,
            $this->isMariaDb() => \sprintf('SET STATEMENT lock_wait_timeout = %d FOR DROP INDEX %s ON %s', self::WAIT, $name, $this->connection->quoteSingleIdentifier($table)),
            default => 'DROP INDEX ' . $name,
        });
    }

    /** @return array<string, array{string, bool}> the columns of each index of the store by its name, and whether it can be used */
    private function present(string $table): array
    {
        $indexes = [];

        if ($this->isPostgreSql()) {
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
            foreach ($this->connection->createSchemaManager()->introspectTable($table)->getIndexes() as $index) {
                $indexes[$index->getName()] = [implode(',', $index->getUnquotedColumns()), true];
            }
        }

        return array_filter($indexes, TypeTableNames::isAnIndex(...), \ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, array<string, string>> by table: the name a new type gives an index, by its columns */
    private function wanted(TypeDefinition $definition, MajorVersion $major): array
    {
        $wanted = [];

        foreach ($this->schema->of($definition, $major)->getTables() as $table) {
            $name = $table->getObjectName()->getUnqualifiedName()->getValue();
            $wanted[$name] = [];

            foreach ($table->getIndexes() as $index) {
                if (TypeTableNames::isAnIndex($index->getName())) {
                    $wanted[$name][implode(',', $index->getUnquotedColumns())] = $index->getName();
                }
            }
        }

        return $wanted;
    }

    private function isPostgreSql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    private function isMariaDb(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
