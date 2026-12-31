<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\LookupIndexes;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalLookupIndexes implements LookupIndexes
{
    /** In seconds. While MariaDB waits for the table, every other query of it waits too. */
    private const int WAIT = 5;

    public function __construct(private Connection $connection) {}

    public function build(TypeDefinition $definition, MajorVersion $major): void
    {
        $table = TypeTableNames::data($definition->name, $major);
        $present = $this->present($table);

        foreach (array_keys($present, false, true) as $broken) {
            $this->drop($table, $broken);
        }

        $missing = array_diff_key(self::lookups($definition, $table), array_filter($present));

        foreach ($missing as $name => $lookup) {
            $this->create($table, $name, $lookup);
        }

        if ($missing !== []) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s %s', $this->isMariaDb() ? 'TABLE' : '', $this->connection->quoteSingleIdentifier($table)))->free();
        }
    }

    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
    {
        $table = TypeTableNames::data($definition->name, $major);

        foreach (array_keys(array_diff_key($this->present($table), self::lookups($definition, $table))) as $name) {
            $this->drop($table, $name);
        }
    }

    private function create(string $table, string $name, Lookup $lookup): void
    {
        $columns = array_map(static fn(FieldName $field): string => $field->value, iterator_to_array($lookup->fields(), false));
        $on = \sprintf('%s ON %s (%s)', $this->connection->quoteSingleIdentifier($name), $this->connection->quoteSingleIdentifier($table), implode(', ', array_map($this->connection->quoteSingleIdentifier(...), [...$columns, 'id'])));

        $this->connection->executeStatement(match (true) {
            $this->isPostgreSql() => 'CREATE INDEX CONCURRENTLY ' . $on,
            // Without the last words it would lock the table where it cannot do without, and not say so.
            $this->isMariaDb() => \sprintf('SET STATEMENT lock_wait_timeout = %d FOR CREATE INDEX %s ALGORITHM = INPLACE LOCK = NONE', self::WAIT, $on),
            default => 'CREATE INDEX ' . $on,
        });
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

    /** @return array<string, bool> the indexes of lookups by their names, and whether they can be used */
    private function present(string $table): array
    {
        if ($this->isPostgreSql()) {
            /** @var array<string, bool> $indexes */
            $indexes = $this->connection->fetchAllKeyValue(
                'SELECT c.relname, i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(CAST(? AS text))',
                [$table],
            );
        } else {
            $indexes = array_map(static fn(): bool => true, $this->connection->createSchemaManager()->introspectTable($table)->getIndexes());
        }

        return array_filter($indexes, TypeTableNames::isOfALookup(...), \ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, Lookup> by the names of their indexes */
    private static function lookups(TypeDefinition $definition, string $table): array
    {
        $lookups = [];

        foreach ($definition->lookups as $lookup) {
            $lookups[TypeTableNames::lookup($table, $lookup)] = $lookup;
        }

        return $lookups;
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
