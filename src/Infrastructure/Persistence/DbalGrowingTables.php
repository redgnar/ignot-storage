<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\GrowingTables;
use App\Application\Types\TypeGrowth;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Lookups;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;

final readonly class DbalGrowingTables implements GrowingTables
{
    /** Rows of one transaction. */
    private const int PORTION = 10_000;

    /** In seconds. It would be a pity to give up on the lock after the table was copied. */
    private const int WAIT_AFTER_A_COPY = 5;

    private const array TEXTS = ['string', 'text'];

    /** Changes that are caught up with while nobody writes, and how often it is tried to get there. */
    private const int FEW_CHANGES = 500;
    private const int ROUNDS = 10;

    private TypeSchema $schema;

    private ShortWaits $waits;
    private FoldedColumns $folded;

    /** @param int $seconds how long it goes on asking for a lock */
    public function __construct(private Connection $connection, int $seconds = 10)
    {
        $this->schema = new TypeSchema($connection);
        $this->waits = new ShortWaits($connection, $seconds);
        $this->folded = new FoldedColumns($connection, $this->waits);
    }

    public function prepare(TypeGrowth $growth): void
    {
        $former = $this->schema->of($growth->former, $growth->major, $growth->keepsFiles);
        $new = $this->schema->of($growth->new, $growth->major, $growth->keepsFiles);
        $this->removeLeftovers($growth, $former);
        $longest = TypeSchema::longestTexts($growth->new, $growth->major);
        $searchable = TypeSchema::searchable($growth->new, $growth->major);

        foreach ($new->getTables() as $table) {
            $name = self::nameOf($table);

            if ($former->hasTable($name)) {
                $present = $this->table($name);
                $this->adapt($name, $table, $longest[$name] ?? [], false);
                $fields = array_filter($searchable[$name] ?? [], static fn(FieldName $field): bool => $present->hasColumn($field->value) && !$present->hasColumn(TypeTableNames::folded($field)));

                if ($fields !== []) {
                    $this->folded->fill($name, ...$fields);
                }
            } else {
                $this->create($table);
            }
        }

        foreach (self::newStructures($growth) as $structure) {
            $this->fill($structure, TypeTableNames::data($growth->new->name, $growth->major));
        }
    }

    public function switch(TypeGrowth $growth, callable $save): void
    {
        $this->outgrow($growth);
        $since = $this->foldBesideOthers($growth);
        $this->waits->transaction(function () use ($growth, $save, $since): void {
            new TypeGate($this->connection)->close($growth->new->name);
            $this->foldSince($growth, $since);

            foreach (self::newStructures($growth) as $structure) {
                $this->catchUp($structure, $growth);
            }

            $save();
        });
    }

    /** Does what takes an index that the former definition has its unique values by, now that nothing refuses the change any more. */
    private function outgrow(TypeGrowth $growth): void
    {
        $former = $this->schema->of($growth->former, $growth->major, $growth->keepsFiles);
        $longest = TypeSchema::longestTexts($growth->new, $growth->major);

        foreach ($this->schema->of($growth->new, $growth->major, $growth->keepsFiles)->getTables() as $table) {
            if ($former->hasTable(self::nameOf($table))) {
                $this->adapt(self::nameOf($table), $table, $longest[self::nameOf($table)] ?? [], true);
            }
        }
    }

    public function finish(TypeDefinition $definition, MajorVersion $major): void
    {
        $platform = $this->connection->getDatabasePlatform();

        foreach ($this->schema->of($definition, $major)->getTables() as $table) {
            $name = self::nameOf($table);

            // Those who wrote by the former definition needed it until the switch.
            foreach ($this->table($name)->getColumns() as $column) {
                if (TypeTableNames::isFolded(self::columnName($column)) && !$table->hasColumn(self::columnName($column))) {
                    $this->dropColumn($name, self::columnName($column));
                }
            }

            // SQLite has them from the beginning, because it cannot add them.
            if ($platform instanceof SQLitePlatform) {
                continue;
            }

            $valid = new PresentForeignKeys($this->connection)->of($name);

            foreach ($table->getForeignKeys() as $key) {
                $constraint = TypeTableNames::foreignKey($name);

                if (!isset($valid[$constraint])) {
                    // Every row was written by the store, so MariaDB does not look, and PostgreSQL looks afterwards, holding nobody up.
                    $this->waits->execute($platform->getCreateForeignKeySQL($key, $this->quoted($name)) . ($platform instanceof PostgreSQLPlatform ? ' NOT VALID' : ', ALGORITHM = INPLACE, LOCK = NONE'));
                }

                if ($platform instanceof PostgreSQLPlatform && !($valid[$constraint] ?? false)) {
                    $this->waits->execute(\sprintf('ALTER TABLE %s VALIDATE CONSTRAINT %s', $this->quoted($name), $this->quoted($constraint)));
                }
            }
        }
    }

    /** One that is not there is not an error. */
    public function dropColumn(string $table, string $column): void
    {
        $present = $this->table($table);

        if ($present->hasColumn($column)) {
            foreach ($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $this->indexesWith($present, $column) : [] as $index) {
                $this->connection->executeStatement('DROP INDEX ' . $this->quoted($index));
            }

            $this->alter($table, [...$this->dropsOfIndexes($present, $column), 'DROP COLUMN ' . $this->quoted($column)]);
        }
    }

    /** The former definition is still the active one, so nothing has a value in what it does not name. */
    private function removeLeftovers(TypeGrowth $growth, Schema $former): void
    {
        foreach ($this->schema->present($growth->former->name, $growth->major) as $name) {
            if (!$former->hasTable($name)) {
                $this->waits->execute('DROP TABLE ' . $this->quoted($name));

                continue;
            }

            foreach ($this->table($name)->getColumns() as $column) {
                $left = self::columnName($column);

                if (!$former->getTable($name)->hasColumn($left)) {
                    $this->dropColumn($name, $left);
                }
            }
        }
    }

    private function create(Table $table): void
    {
        // Foreign keys would hold up those who write objects, or be broken by who deletes one and does not know the table.
        foreach ($this->schema->bare($table) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * @param array<string, int> $longest how many characters a text can have, by its column
     * @param bool $withUnique whether what is unique by the former definition may lose its index
     */
    private function adapt(string $name, Table $wanted, array $longest, bool $withUnique): void
    {
        $this->dropOutgrown($this->table($name), $wanted, $longest, $withUnique);
        $present = $this->table($name);
        $platform = $this->connection->getDatabasePlatform();
        $together = [];

        foreach ($wanted->getColumns() as $column) {
            $columnName = self::columnName($column);

            if (!$present->hasColumn($columnName)) {
                $this->alter($name, [\sprintf('ADD COLUMN %s %s', $this->quoted($columnName), $this->typeOf($column))]);

                continue;
            }

            $before = $present->getColumn($columnName);
            $type = $this->widerType($before, $column, $longest[$columnName] ?? 0);
            $loosened = $before->getNotnull() && !$column->getNotnull();

            if (!$withUnique && ($longest[$columnName] ?? 0) > TextMaxLength::MAX_FILTERABLE && $this->isUnique($present, $columnName)) {
                continue;
            }

            if (($longest[$columnName] ?? 0) > TextMaxLength::MAX_FILTERABLE && $platform instanceof PostgreSQLPlatform) {
                $this->dropIndexesWith($present, $columnName);
                $present = $this->table($name);
            }

            if ($type === null && !$loosened) {
                continue;
            }

            if ($platform instanceof AbstractMySQLPlatform) {
                array_push($together, ...$this->changesInMariaDb($present, $before, $type, $loosened));
            } else {
                $this->change($present, $before, $type, $loosened);
                // An index that covers two of the columns went with the first.
                $present = $this->table($name);
            }
        }

        // Each alone could copy the table, and one that gets longer needs the room in an index that another one gives back.
        if ($together !== []) {
            $this->alter($name, array_values(array_unique($together)), self::WAIT_AFTER_A_COPY);
        }
    }

    /**
     * One that goes anyway would refuse texts that are too long together, or the longer columns themselves.
     *
     * @param array<string, int> $longest how many characters a text can have, by its column
     */
    private function dropOutgrown(Table $present, Table $wanted, array $longest, bool $withUnique): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof SQLitePlatform) {
            return;
        }

        foreach ($present->getIndexes() as $index) {
            // MariaDB has room for the longest texts that are unique, because their index is without the id.
            $canOutgrow = TypeTableNames::isOfALookup($index->getName()) || ($withUnique && $platform instanceof PostgreSQLPlatform && TypeTableNames::isUnique($index->getName()));
            $characters = array_sum(array_map(static fn(string $column): int => $longest[$column] ?? 0, $index->getUnquotedColumns()));

            if ($canOutgrow && !$wanted->hasIndex($index->getName()) && $characters > Lookups::MAX_CHARACTERS) {
                $this->dropIndex($present, $index->getName());
            }
        }
    }

    private function dropIndex(Table $table, string $index): void
    {
        $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? $this->connection->executeStatement('DROP INDEX CONCURRENTLY ' . $this->quoted($index))
            : $this->alter(self::nameOf($table), ['DROP INDEX ' . $this->quoted($index)]);
    }

    /** A longer text would be refused, because it does not fit into the index. */
    private function dropIndexesWith(Table $table, string $column): void
    {
        foreach ($this->indexesWith($table, $column) as $index) {
            $this->dropIndex($table, $index);
        }
    }

    /** @return string|null null when the column stays, because every value the field can have fits already */
    private function widerType(Column $present, Column $wanted, int $longest): ?string
    {
        $platform = $this->connection->getDatabasePlatform();
        [$before, $after] = [$present->getTypeName(), $wanted->getTypeName()];

        // SQLite holds no text to the length of its column.
        if ($platform instanceof SQLitePlatform || !\in_array($after, self::TEXTS, true)) {
            return null;
        }

        $wider = match (true) {
            // PostgreSQL would write the table again, and has an index on any text. MariaDB has none.
            $before === 'text' => $after === 'string' && $platform instanceof AbstractMySQLPlatform,
            // What is wider than a text to filter by was left by an interrupted change, and MariaDB counts it whole in an index.
            $after === 'string' && $platform instanceof AbstractMySQLPlatform => $wanted->getLength() !== $present->getLength(),
            $after === 'string' => $wanted->getLength() > $present->getLength(),
            // Here it is MariaDB that would write the table again.
            default => $platform instanceof PostgreSQLPlatform || $longest > $present->getLength(),
        };

        return $wider ? $this->typeOf($wanted) : null;
    }

    private function change(Table $table, Column $column, ?string $type, bool $loosened): void
    {
        $tableName = self::nameOf($table);
        $name = $this->quoted(self::columnName($column));

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->loosenInSqlite($table, $column);
        } else {
            $this->alter($tableName, [
                ...$type === null ? [] : [\sprintf('ALTER COLUMN %s TYPE %s', $name, $type)],
                ...$loosened ? [\sprintf('ALTER COLUMN %s DROP NOT NULL', $name)] : [],
            ]);
        }
    }

    /** @return list<string> */
    private function changesInMariaDb(Table $table, Column $column, ?string $type, bool $loosened): array
    {
        // No index can have a whole text in it.
        $drops = $type !== null && !str_contains($type, '(') ? $this->dropsOfIndexes($table, self::columnName($column)) : [];

        return [...$drops, \sprintf('MODIFY %s %s %s', $this->quoted(self::columnName($column)), $type ?? $this->typeOf($column), $loosened || !$column->getNotnull() ? 'NULL' : 'NOT NULL')];
    }

    /** SQLite cannot change a column, only put another one in its place. */
    private function loosenInSqlite(Table $table, Column $column): void
    {
        [$on, $name] = [$this->quoted(self::nameOf($table)), $this->quoted(self::columnName($column))];

        foreach ($this->indexesWith($table, self::columnName($column)) as $index) {
            $this->connection->executeStatement('DROP INDEX ' . $this->quoted($index));
        }

        foreach ([
            // No field can have such a name.
            \sprintf('ALTER TABLE %s ADD COLUMN _loosened %s', $on, $this->typeOf($column)),
            \sprintf('UPDATE %s SET _loosened = %s', $on, $name),
            \sprintf('ALTER TABLE %s DROP COLUMN %s', $on, $name),
            \sprintf('ALTER TABLE %s RENAME COLUMN _loosened TO %s', $on, $name),
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /** Gives every object a row in the table of a new structure. */
    private function fill(string $structure, string $data): void
    {
        $after = null;

        do {
            $within = $after === null ? '1 = 1' : 'id > ?';
            $last = $this->connection->fetchOne(\sprintf('SELECT id FROM %s WHERE %s ORDER BY id LIMIT 1 OFFSET %d', $data, $within, self::PORTION - 1), $after === null ? [] : [$after]);
            $this->waits->transaction(fn() => $this->connection->executeStatement(
                \sprintf('INSERT INTO %s (parent_id) SELECT id FROM %s WHERE %s%s', $structure, $data, $within, $last === false ? '' : ' AND id <= ?'),
                [...$after === null ? [] : [$after], ...$last === false ? [] : [$last]],
            ));
            $after = $last;
        } while ($last !== false);

        TableStatistics::renew($this->connection, $structure);
    }

    /** With those who did not know the structure: their objects have no row, and what they deleted still has one. */
    private function catchUp(string $structure, TypeGrowth $growth): void
    {
        $data = TypeTableNames::data($growth->new->name, $growth->major);
        $written = \sprintf('SELECT object_id FROM %s WHERE seq > ?', TypeTableNames::changes($growth->new->name));
        $since = [$growth->since->value ?? 0];
        $this->connection->executeStatement(\sprintf('DELETE FROM %1$s WHERE parent_id IN (%2$s) AND NOT EXISTS (SELECT 1 FROM %3$s d WHERE d.id = %1$s.parent_id)', $structure, $written, $data), $since);
        $this->connection->executeStatement(\sprintf('INSERT INTO %1$s (parent_id) SELECT d.id FROM %3$s d WHERE d.id IN (%2$s) AND NOT EXISTS (SELECT 1 FROM %1$s s WHERE s.parent_id = d.id)', $structure, $written, $data), $since);
    }

    /**
     * Whoever writes by the former definition does not fold anything.
     *
     * @return int the change up to which it is done
     */
    private function foldBesideOthers(TypeGrowth $growth): int
    {
        $since = $growth->since->value ?? 0;

        for ($round = 0; $round < self::ROUNDS; ++$round) {
            /** @var int|numeric-string $now */
            $now = $this->connection->fetchOne('SELECT last_change FROM types WHERE name = ?', [$growth->new->name->value]);

            if ((int) $now - $since <= self::FEW_CHANGES) {
                break;
            }

            $this->foldSince($growth, $since);
            $since = (int) $now;
        }

        return $since;
    }

    private function foldSince(TypeGrowth $growth, int $since): void
    {
        $former = $this->schema->of($growth->former, $growth->major);

        foreach (TypeSchema::searchable($growth->new, $growth->major) as $table => $fields) {
            $present = $former->hasTable($table) ? $former->getTable($table) : null;
            $fields = array_filter($fields, static fn(FieldName $field): bool => $present?->hasColumn($field->value) === true && !$present->hasColumn(TypeTableNames::folded($field)));

            if ($fields !== []) {
                $this->folded->renew($table, TypeTableNames::changes($growth->new->name), $since, ...$fields);
            }
        }
    }

    /** @param list<string> $changes */
    private function alter(string $table, array $changes, int $wait = 1): void
    {
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // Without it MariaDB would lock the table where it cannot do without, and not say so.
            $changes[] = 'LOCK = NONE';
        }

        $this->waits->execute(\sprintf('ALTER TABLE %s %s', $this->quoted($table), implode(', ', $changes)), $wait);
    }

    /** @return list<string> PostgreSQL drops an index with any of its columns, and MariaDB would leave the others in it */
    private function dropsOfIndexes(Table $table, string $column): array
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? array_map(fn(string $index): string => 'DROP INDEX ' . $this->quoted($index), $this->indexesWith($table, $column))
            : [];
    }

    private function isUnique(Table $table, string $column): bool
    {
        return array_any($this->indexesWith($table, $column), TypeTableNames::isUnique(...));
    }

    /** @return list<string> */
    private function indexesWith(Table $table, string $column): array
    {
        $names = [];

        foreach ($table->getIndexes() as $index) {
            if (!$index->isPrimary() && \in_array($column, $index->getUnquotedColumns(), true)) {
                $names[] = $index->getName();
            }
        }

        return $names;
    }

    private function typeOf(Column $column): string
    {
        $platform = $this->connection->getDatabasePlatform();
        $collation = $column->getPlatformOptions()['collation'] ?? null;

        return Type::getType($column->getTypeName())->getSQLDeclaration($column->toArray(true), $platform)
            . ($platform instanceof PostgreSQLPlatform && \is_string($collation) ? ' COLLATE ' . $this->quoted($collation) : '');
    }

    private function table(string $name): Table
    {
        return $this->connection->createSchemaManager()->introspectTable($name);
    }

    private function quoted(string $name): string
    {
        return $this->connection->quoteSingleIdentifier($name);
    }

    /** @return list<string> the tables of the structures the former definition does not have */
    private static function newStructures(TypeGrowth $growth): array
    {
        $tables = [];

        foreach ($growth->new->fields as $field) {
            if ($field instanceof StructureField && !array_any(iterator_to_array($growth->former->fields), static fn($one): bool => $one->name->value === $field->name->value)) {
                $tables[] = TypeTableNames::part($growth->new->name, $growth->major, $field->name);
            }
        }

        return $tables;
    }

    private static function nameOf(Table $table): string
    {
        return $table->getObjectName()->getUnqualifiedName()->getValue();
    }

    private static function columnName(Column $column): string
    {
        return $column->getObjectName()->getIdentifier()->getValue();
    }
}
