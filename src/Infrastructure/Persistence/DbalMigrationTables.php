<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\CopiedObjects;
use App\Application\Migrations\FailedObjects;
use App\Application\Migrations\Port\MigrationTables;
use App\Application\Types\TypeGrowth;
use App\Domain\Migrations\Migration;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Table;

final readonly class DbalMigrationTables implements MigrationTables
{
    private TypeSchema $schema;
    private ShortWaits $waits;
    private DbalGrowingTables $growing;
    private DbalTypeIndexes $indexes;
    private SharedObjects $shared;

    /** @param int $seconds how long it goes on asking for a lock */
    public function __construct(private Connection $connection, int $seconds = 10)
    {
        $this->schema = new TypeSchema($connection);
        $this->waits = new ShortWaits($connection, $seconds);
        $this->growing = new DbalGrowingTables($connection, $seconds);
        $this->indexes = new DbalTypeIndexes($connection);
        $this->shared = new SharedObjects($connection);
    }

    public function prepare(Type $type, TypeDefinition $new, MajorVersion $to): void
    {
        $this->drop($type, $to);
        $former = $type->definition;

        // Whoever writes an object after the switch leaves the former column empty.
        if ($former->fields->owner() !== null) {
            $this->growing->prepare(new TypeGrowth($former, $former, $type->version->major, null, $type->keepsFiles()));
            $this->indexes->build($former, $type->version->major);
        }

        $present = $this->tables();

        foreach ($this->schema->of($new, $to)->getTables() as $table) {
            if (!\in_array($table->getObjectName()->getUnqualifiedName()->getValue(), $present, true)) {
                foreach ($this->schema->bare($table) as $sql) {
                    $this->connection->executeStatement($sql);
                }
            }
        }

        if ($new->fields->owner() !== null) {
            $objects = TypeTableNames::objects($new->name);
            $type = $this->connection->getDatabasePlatform()->getGuidTypeDeclarationSQL([]);
            $this->waits->execute(\sprintf('ALTER TABLE %s ADD COLUMN %s %s', $objects, TypeTableNames::owner($to), $type));
        }
    }

    public function keepDeleted(Type $type, TypeDefinition $new, MajorVersion $to): void
    {
        $objects = TypeTableNames::objects($new->name);
        [$before, $after] = [$type->definition->fields->owner(), $new->fields->owner()];
        $isSameOwner = $before !== null && $after !== null && $before->to->value === $after->to->value;

        // The content of a deleted object is gone, so only the registry still knows what it depended on.
        if ($isSameOwner) {
            $this->connection->executeStatement(\sprintf('UPDATE %s SET %s = %s WHERE deleted', $objects, TypeTableNames::owner($to), TypeTableNames::owner($type->version->major)));
        }

        if ($before !== null) {
            $this->keepOwners($type, $before->to, $isSameOwner);
        }

        if ($new->versioned && !$type->definition->versioned) {
            $this->connection->executeStatement(\sprintf(
                'INSERT INTO %s (object_id, rev, type_major, type_minor, created_at, created_by) SELECT id, rev, %d, 0, updated_at, updated_by FROM %s WHERE deleted',
                TypeTableNames::revisions($new->name),
                $to->value,
                $objects,
            ));
        }
    }

    private function keepOwners(Type $type, TypeName $ownerType, bool $isSameOwner): void
    {
        [$owners, $objects, $owner] = [TypeTableNames::owners($type->definition->name), TypeTableNames::objects($type->definition->name), TypeTableNames::owner($type->version->major)];
        // An abandoned migration may have left others.
        $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE object_id IN (SELECT id FROM %s WHERE %s IS NOT NULL)', $owners, $objects, $owner));

        if (!$isSameOwner) {
            $this->connection->executeStatement(
                \sprintf('INSERT INTO %1$s (object_id, owner_type, owner_id) SELECT id, ?, %3$s FROM %2$s WHERE deleted AND NOT erased AND %3$s IS NOT NULL', $owners, $objects, $owner),
                [$ownerType->value],
            );
        }
    }

    public function count(Type $type, MajorVersion $major): int
    {
        /** @var int|numeric-string $count */
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM ' . TypeTableNames::data($type->definition->name, $major));

        return (int) $count;
    }

    public function next(Type $type, ?ObjectId $after, int $limit): ObjectIds
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            \sprintf('SELECT id FROM %s%s ORDER BY id LIMIT %d', TypeTableNames::data($type->definition->name, $type->version->major), $after === null ? '' : ' WHERE id > ?', $limit),
            $after === null ? [] : [$after->value],
        );

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids));
    }

    public function keep(Type $type, TypeDefinition $new, MajorVersion $to, CopiedObjects $objects): void
    {
        $tables = $ids = [];
        $isFirstRevision = $new->versioned && !$type->definition->versioned;

        foreach ($objects as $object) {
            $ids[] = $object->id->value;

            if ($isFirstRevision) {
                $tables[TypeTableNames::revisions($new->name)][] = [[
                    'object_id' => $object->id->value,
                    'rev' => $object->revision->value,
                    'type_major' => $to->value,
                    'type_minor' => 0,
                    'content' => $object->content->toJson(),
                    'created_at' => RegistryRow::moment($object->changed),
                    'created_by' => $object->changed->by->value,
                ]];
            }

            foreach (ObjectRows::of($new, $to, $object->id, $object->content) as $table => $rows) {
                $tables[$table][] = $rows;
            }
        }

        $insert = new ObjectRows($this->connection);

        foreach ($tables as $table => $rows) {
            $insert->insert($table, ...array_merge(...$rows));
        }

        $owner = $new->fields->owner();

        if ($owner !== null) {
            $registry = TypeTableNames::objects($new->name);
            $this->connection->executeStatement(
                \sprintf('UPDATE %1$s SET %2$s = (SELECT d.%3$s FROM %4$s d WHERE d.id = %1$s.id) WHERE id IN (?)', $registry, TypeTableNames::owner($to), $this->connection->quoteSingleIdentifier($owner->name->value), TypeTableNames::data($new->name, $to)),
                [$ids],
                [ArrayParameterType::STRING],
            );
        }
    }

    public function shared(Migration $migration, TypeDefinition $new, int $limit): FailedObjects
    {
        return $this->shared->next($migration, $new, $limit);
    }

    public function complete(TypeDefinition $new, MajorVersion $to): bool
    {
        if ($this->indexes->buildNext($new, $to)) {
            return true;
        }

        $this->growing->finish($new, $to);

        foreach ($this->dataTables($new->name, $to) as $table) {
            TableStatistics::renew($this->connection, $table);
        }

        return false;
    }

    public function drop(Type $type, MajorVersion $major): void
    {
        $name = $type->definition->name;

        if ($major->value === $type->version->major->value) {
            throw new \LogicException(\sprintf('Version %d of the type "%s" is the active one.', $major->value, $name->value));
        }

        $needless = [
            ...$this->dataTables($name, $major),
            // The new version alone has them, so they are empty or hold what was made for it.
            ...$type->definition->versioned ? [] : [TypeTableNames::revisions($name)],
            ...TypeTableNames::hasMigrated($type->definition, $type->version->major) ? [] : [TypeTableNames::migrated($name)],
            ...TypeTableNames::hasOwners($type->version->major) ? [] : [TypeTableNames::owners($name)],
            ...$type->keepsFiles() ? [] : [TypeTableNames::files($name)],
        ];

        foreach (array_intersect($needless, $this->tables()) as $table) {
            $this->waits->execute('DROP TABLE ' . $this->connection->quoteSingleIdentifier($table));
        }

        $this->growing->dropColumn(TypeTableNames::objects($name), TypeTableNames::owner($major));
    }

    /** @return list<string> the parts before the table they point at */
    private function dataTables(TypeName $type, MajorVersion $major): array
    {
        return array_values(array_filter($this->schema->present($type, $major), static fn(string $table): bool => str_starts_with($table, TypeTableNames::data($type, $major))));
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_map(static fn(OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(), $this->connection->createSchemaManager()->introspectTableNames());
    }
}
