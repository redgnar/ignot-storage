<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\MySQLSchemaManager;
use Doctrine\DBAL\Schema\Table;

/** All tables of the types, read at once: one query for each kind of thing, however many there are. */
final readonly class PresentTables
{
    /** @var array<string, Table> */
    private array $tables;

    /** @var array<string, list<string>> by the names of the types */
    private array $names;

    /** @var array<string, array<string, array{string, bool}>> by the names of the tables */
    private array $indexes;

    /** @var array<string, array<string, bool>> by the names of the tables */
    private array $foreignKeys;

    public function __construct(Connection $connection)
    {
        $tables = $names = $indexes = $foreignKeys = [];
        $isPostgreSql = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        foreach (self::read($connection) as $name => $table) {
            $tables[$name] = $table;
            $names[TypeTableNames::parse($name)[0] ?? ''][] = $name;

            if (!$isPostgreSql) {
                $indexes[$name] = PresentIndexes::in($table);
                $foreignKeys[$name] = PresentForeignKeys::in($table);
            }
        }

        $this->tables = $tables;
        $this->names = $names;
        $this->indexes = $isPostgreSql ? new PresentIndexes($connection)->all() : $indexes;
        $this->foreignKeys = $isPostgreSql ? new PresentForeignKeys($connection)->all() : $foreignKeys;
    }

    /** @return \Generator<string, Table> */
    private static function read(Connection $connection): \Generator
    {
        $schema = $connection->getDatabasePlatform() instanceof MariaDBPlatform ? new MySQLSchemaManager($connection, new MariaDbWithoutJson()) : $connection->createSchemaManager();
        // Nothing can be left out before it is read, and Doctrine cannot read the tables that SQLite keeps its full-text search in.
        $isSqlite = $connection->getDatabasePlatform() instanceof SQLitePlatform;

        foreach ($isSqlite ? $schema->introspectTableNames() : $schema->introspectTables() as $one) {
            $place = $one instanceof Table ? $one->getObjectName() : $one;
            $name = $place->getUnqualifiedName()->getValue();

            if ($place->getQualifier() === null && TypeTableNames::parse($name) !== null) {
                yield $name => $one instanceof Table ? $one : $schema->introspectTable($name);
            }
        }
    }

    /** @return list<string> */
    public function names(string $type): array
    {
        return $this->names[$type] ?? [];
    }

    public function table(string $name): Table
    {
        return $this->tables[$name];
    }

    /** @return array<string, array{string, bool}> as PresentIndexes has them */
    public function indexes(string $table): array
    {
        return $this->indexes[$table] ?? [];
    }

    /** @return array<string, bool> as PresentForeignKeys has them */
    public function foreignKeys(string $table): array
    {
        return $this->foreignKeys[$table] ?? [];
    }
}
