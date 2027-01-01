<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\Port\TypeIndexes;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\UniqueFields;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalTypeIndexes implements TypeIndexes
{
    /** In seconds. While MariaDB waits for the table, every other query of it waits too. */
    private const int WAIT = 5;

    /** MariaDB has no more on a table, and one of them is the primary key. */
    private const int MOST = 63;

    /** How often a unique index is built when objects shared a value for a moment only. */
    private const int ATTEMPTS = 3;

    private TypeSchema $schema;

    private PresentIndexes $present;

    public function __construct(private Connection $connection)
    {
        $this->schema = new TypeSchema($connection);
        $this->present = new PresentIndexes($connection);
    }

    public function refuseSharedValues(TypeDefinition $definition, MajorVersion $major): void
    {
        $table = TypeTableNames::data($definition->name, $major);
        $present = array_filter($this->present->of($table), static fn(array $index): bool => $index[1]);
        $columns = $this->connection->createSchemaManager()->introspectTable($table);
        $rules = array_filter(
            iterator_to_array($definition->unique),
            static fn(UniqueFields $fields): bool => !isset($present[TypeTableNames::unique($table, $fields)])
                && array_all(iterator_to_array($fields), static fn(FieldName $name): bool => $columns->hasColumn($name->value)),
        );
        $values = new SharedValueFinder($this->connection)->values($table, $rules);

        if (\count($values) > 0) {
            throw ValuesShared::in($definition->name, $values);
        }
    }

    public function build(TypeDefinition $definition, MajorVersion $major): void
    {
        foreach ($this->wanted($definition, $major) as $table => $wanted) {
            $present = $this->present->of($table);

            foreach ($present as $name => [, $usable]) {
                if (!$usable) {
                    $this->drop($table, $name);
                    unset($present[$name]);
                }
            }

            $missing = array_diff_key($wanted, array_flip(array_column($present, 0)));

            if (\count($present) + \count($missing) > self::MOST) {
                // The unique ones are few enough to stay, and without them objects would come to share values.
                $present = $this->dropUnwanted($table, $present, $wanted, false);
            }

            foreach ($missing as $columns => $name) {
                $name = $this->freeName($table, $name, $present);
                TypeTableNames::isUnique($name) ? $this->createUnique($definition, $major, $name, $columns) : $this->create($table, $name, $columns);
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
            $present = $this->present->of($table);

            foreach (array_diff_key($wanted, array_flip(array_column($present, 0))) as $columns => $name) {
                $this->connection->executeStatement(self::creation($name) . $this->definition($table, $this->freeName($table, $name, $present), $columns));

                return true;
            }
        }

        return false;
    }

    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
    {
        foreach ($this->wanted($definition, $major) as $table => $wanted) {
            $this->dropUnwanted($table, $this->present->of($table), $wanted);
        }
    }

    /**
     * @param array<string, array{string, bool}> $present
     * @param array<string, string> $wanted
     * @param bool $withUnique whether those that refuse values go too
     *
     * @return array<string, array{string, bool}> those that stay
     */
    private function dropUnwanted(string $table, array $present, array $wanted, bool $withUnique = true): array
    {
        $staying = array_filter($present, static fn(array $index, string $name): bool => isset($wanted[$index[0]]) || (!$withUnique && TypeTableNames::isUnique($name)), \ARRAY_FILTER_USE_BOTH);

        foreach (array_keys(array_diff_key($present, $staying)) as $name) {
            $this->drop($table, $name);
        }

        return $staying;
    }

    private function createUnique(TypeDefinition $definition, MajorVersion $major, string $name, string $columns): void
    {
        $table = TypeTableNames::data($definition->name, $major);

        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            try {
                $this->create($table, $name, $columns);

                return;
            } catch (UniqueConstraintViolationException) {
                // PostgreSQL leaves it half built, and it may go on refusing objects.
                if (isset($this->present->of($table)[$name])) {
                    $this->drop($table, $name);
                }

                $this->refuseSharedValues($definition, $major);
            }
        }

        throw new DefinitionLockTaken();
    }

    private function create(string $table, string $name, string $columns): void
    {
        $on = $this->definition($table, $name, $columns);

        $this->connection->executeStatement(match (true) {
            $this->isPostgreSql() => self::creation($name) . 'CONCURRENTLY ' . $on,
            // Without the last words it would lock the table where it cannot do without, and not say so.
            $this->isMariaDb() => \sprintf('SET STATEMENT lock_wait_timeout = %d FOR %s%s ALGORITHM = INPLACE LOCK = NONE', self::WAIT, self::creation($name), $on),
            default => self::creation($name) . $on,
        });
    }

    private static function creation(string $name): string
    {
        return TypeTableNames::isUnique($name) ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ';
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
        for ($number = 1; !TypeTableNames::isNamedAfterItsFields($name) && isset($present[$name = TypeTableNames::index($table, $number)]); ++$number);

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
