<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TablesInspector;
use App\Application\Types\TablesFinding;
use App\Application\Types\TablesFindings;
use App\Application\Types\TablesProblem;
use App\Application\Types\TypeNames;
use App\Domain\Migrations\Migrations;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Table;

final readonly class DbalTablesInspector implements TablesInspector
{
    /** More would not go into the memory of a worker. */
    private const int MOST_TOGETHER = 3000;

    private const array TEXTS = ['string', 'text'];

    private TypeSchema $schema;

    /** @param PresentTables|null $together null to ask the database for each table */
    public function __construct(private Connection $connection, private ?PresentTables $together = null)
    {
        $this->schema = new TypeSchema($connection);
    }

    public function names(): TypeNames
    {
        /** @var list<string> $names */
        $names = $this->connection->fetchFirstColumn('SELECT name FROM types');

        foreach ($this->tables() as $table) {
            $names[] = TypeTableNames::parse($table)[0] ?? '';
        }

        $names = array_unique(array_filter($names, static fn(string $name): bool => $name !== ''));
        sort($names);

        return new TypeNames(...array_map(static fn(string $name): TypeName => new TypeName($name), $names));
    }

    public function together(): self
    {
        return \count($this->tables()) > self::MOST_TOGETHER ? $this : new self($this->connection, new PresentTables($this->connection));
    }

    public function inspect(TypeName $name, ?Type $type, Migrations $migrations): TablesFindings
    {
        $present = $this->together?->names($name->value)
            ?? array_values(array_filter($this->tables(), static fn(string $table): bool => (TypeTableNames::parse($table)[0] ?? null) === $name->value));

        if ($type === null) {
            return new TablesFindings(...array_map(static fn(string $table): TablesFinding => new TablesFinding(TablesProblem::Left, 'table ' . $table), $present));
        }

        if (!$type->isActive()) {
            return new TablesFindings(new TablesFinding(TablesProblem::NotDefined, 'type ' . $name->value));
        }

        $beside = self::beside($type, $migrations);
        $findings = [];
        $wanted = [];

        foreach ($this->schema->of($type->definition, $type->version->major, $type->keepsFiles())->getTables() as $table) {
            $wanted[] = $tableName = $table->getObjectName()->getUnqualifiedName()->getValue();
            $found = \in_array($tableName, $present, true)
                ? $this->compare($type, $tableName, $table, $beside)
                : [new TablesFinding(TablesProblem::Missing, 'table ' . $tableName)];
            array_push($findings, ...$found);
        }

        foreach (array_diff($present, $wanted) as $tableName) {
            if (!self::isKept(TypeTableNames::parse($tableName)[1] ?? '', $beside, \count($migrations) > 0)) {
                $findings[] = new TablesFinding(TablesProblem::Left, 'table ' . $tableName);
            }
        }

        return new TablesFindings(...$findings);
    }

    /**
     * @param list<int> $beside
     *
     * @return list<TablesFinding>
     */
    private function compare(Type $type, string $name, Table $wanted, array $beside): array
    {
        $schema = $this->connection->createSchemaManager();
        $present = $this->together?->table($name) ?? $schema->introspectTable($name);
        $difference = $schema->createComparator(new ComparatorConfig()->withDetectRenamedColumns(false))->compareTables($present, $wanted);
        $kept = $name === TypeTableNames::objects($type->definition->name) ? array_map(static fn(int $major): string => TypeTableNames::owner(new MajorVersion($major)), $beside) : [];
        $longest = TypeSchema::longestTexts($type->definition, $type->version->major)[$name] ?? null;
        $findings = [];

        foreach ($difference->getAddedColumns() as $column) {
            $findings[] = new TablesFinding(TablesProblem::Missing, self::column($name, $column));
        }

        foreach ($difference->getDroppedColumns() as $column) {
            if (!\in_array($column->getObjectName()->getIdentifier()->getValue(), $kept, true)) {
                $findings[] = new TablesFinding(TablesProblem::Left, self::column($name, $column));
            }
        }

        foreach ($difference->getChangedColumns() as $column) {
            if ($longest === null || !$this->holdsAsMuch($column, $longest)) {
                $findings[] = new TablesFinding(TablesProblem::Different, self::column($name, $column->getOldColumn()));
            }
        }

        if (self::primaryKey($present) !== self::primaryKey($wanted)) {
            $findings[] = new TablesFinding(TablesProblem::Different, 'primary key of ' . $name);
        }

        return [...$findings, ...$this->indexes($name, $wanted, $kept), ...$this->foreignKeys($name, $present, $wanted)];
    }

    /**
     * A change that was broken off leaves columns wider than they have to be, or without the demand for a value.
     *
     * @param array<string, int> $longest how many characters a text can have, by its column
     */
    private function holdsAsMuch(ColumnDiff $difference, array $longest): bool
    {
        [$present, $wanted] = [$difference->getOldColumn(), $difference->getNewColumn()];

        if ($present->getNotnull() && !$wanted->getNotnull()) {
            return false;
        }

        if (!\in_array($present->getTypeName(), self::TEXTS, true) || !\in_array($wanted->getTypeName(), self::TEXTS, true)) {
            return $this->connection->getDatabasePlatform()->columnsEqual((clone $present)->setNotnull($wanted->getNotnull()), $wanted);
        }

        // SQLite holds no text to the length of its column.
        $isLongEnough = $present->getTypeName() === 'text' || $this->connection->getDatabasePlatform() instanceof SQLitePlatform
            || $present->getLength() >= ($wanted->getLength() ?? $longest[$wanted->getObjectName()->getIdentifier()->getValue()] ?? \PHP_INT_MAX);

        return $isLongEnough && ($present->getPlatformOptions()['collation'] ?? null) === ($wanted->getPlatformOptions()['collation'] ?? null);
    }

    /**
     * @param list<string> $kept columns of another version, whose indexes stay with them
     *
     * @return list<TablesFinding>
     */
    private function indexes(string $name, Table $wanted, array $kept): array
    {
        $missing = $findings = [];

        foreach ($wanted->getIndexes() as $index) {
            if (!$index->isPrimary()) {
                $missing[implode(',', $index->getUnquotedColumns())] = true;
            }
        }

        $all = $missing;

        foreach ($this->together?->indexes($name) ?? new PresentIndexes($this->connection)->of($name) as $index => [$columns, $isUsed]) {
            $problem = match (true) {
                array_intersect(explode(',', $columns), $kept) !== [] => null,
                !isset($all[$columns]) => TablesProblem::Left,
                !$isUsed => TablesProblem::Unfinished,
                default => null,
            };
            unset($missing[$columns]);

            if ($problem !== null) {
                $findings[] = new TablesFinding($problem, \sprintf('index %s of %s (%s)', $index, $name, $columns));
            }
        }

        foreach (array_keys($missing) as $columns) {
            $findings[] = new TablesFinding(TablesProblem::Missing, \sprintf('index of %s (%s)', $name, $columns));
        }

        return $findings;
    }

    /** @return list<TablesFinding> */
    private function foreignKeys(string $name, Table $present, Table $wanted): array
    {
        $describe = static fn(ForeignKeyConstraint $key): string => \sprintf('foreign key of %s (%s) to %s', $name, implode(',', $key->getUnquotedLocalColumns()), $key->getUnqualifiedForeignTableName());
        $before = array_map($describe, $wanted->getForeignKeys());
        $now = array_map($describe, $present->getForeignKeys());
        $findings = [
            ...array_map(static fn(string $key): TablesFinding => new TablesFinding(TablesProblem::Missing, $key), array_values(array_diff($before, $now))),
            ...array_map(static fn(string $key): TablesFinding => new TablesFinding(TablesProblem::Left, $key), array_values(array_diff($now, $before))),
        ];

        foreach ($this->together?->foreignKeys($name) ?? new PresentForeignKeys($this->connection)->of($name) as $key => $isValid) {
            if (!$isValid) {
                $findings[] = new TablesFinding(TablesProblem::Unfinished, \sprintf('foreign key %s of %s', $key, $name));
            }
        }

        return $findings;
    }

    /** @return list<int> the other versions that have tables too: the next one while a migration runs, and the former one after it */
    private static function beside(Type $type, Migrations $migrations): array
    {
        $majors = [];

        foreach ($migrations as $migration) {
            if ($migration->hasTables) {
                array_push($majors, $migration->from->major->value, $migration->to()->value);
            }
        }

        return array_values(array_diff(array_unique($majors), [$type->version->major->value]));
    }

    /** @param list<int> $beside */
    private static function isKept(string $part, array $beside, bool $wasMigrated): bool
    {
        return match (true) {
            $part === 'rejected' => $wasMigrated,
            \in_array($part, TypeTableNames::SHARED, true) => $beside !== [],
            default => \in_array((int) $part, $beside, true),
        };
    }

    private static function column(string $table, Column $column): string
    {
        return \sprintf('column %s.%s', $table, $column->getObjectName()->getIdentifier()->getValue());
    }

    /** @return list<string> */
    private static function primaryKey(Table $table): array
    {
        return $table->getPrimaryKey()?->getUnquotedColumns() ?? [];
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_map(static fn(OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(), $this->connection->createSchemaManager()->introspectTableNames());
    }
}
