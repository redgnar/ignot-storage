<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Files\ClaimFiles;
use App\Application\Objects\CheckReferences;
use App\Application\Objects\CheckValues;
use App\Application\Objects\DeleteObject;
use App\Application\Objects\DeleteTogether;
use App\Application\Objects\FitRevision;
use App\Application\Objects\GetVersionedType;
use App\Application\Objects\ListObjects;
use App\Application\Objects\LockingOrder;
use App\Application\Objects\LockObjects;
use App\Application\Objects\LookBackAtDeletion;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ReferenceTargets;
use App\Application\Objects\Port\ValueHolders;
use App\Application\Objects\ReadSelection;
use App\Application\Objects\RestoredObject;
use App\Application\Objects\RestoreRevision;
use App\Application\Objects\RestoreTogether;
use App\Application\Objects\SaveObject;
use App\Application\Objects\SaveObjects;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Objects\UniqueChecks;
use App\Application\Objects\WriteObject;
use App\Application\Objects\WriteObjects;
use App\Application\Objects\WrittenObjects;
use App\Application\Types\ChangeType;
use App\Application\Types\CheckTypes;
use App\Application\Types\DefineType;
use App\Application\Types\GetType;
use App\Application\Types\Port\GrowingTables;
use App\Application\Types\Port\TypeIndexes;
use App\Application\Types\ReferencedTypes;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Document\WritesDocuments;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\TextValue;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalDeletionMemory;
use App\Infrastructure\Persistence\DbalFileReader;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalFormerOwnerReader;
use App\Infrastructure\Persistence\DbalGrowingTables;
use App\Infrastructure\Persistence\DbalMigrationRepository;
use App\Infrastructure\Persistence\DbalObjectReader;
use App\Infrastructure\Persistence\DbalObjectRepository;
use App\Infrastructure\Persistence\DbalProfileRepository;
use App\Infrastructure\Persistence\DbalReferenceTargets;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalRevisionReader;
use App\Infrastructure\Persistence\DbalTablesInspector;
use App\Infrastructure\Persistence\DbalTypeIndexes;
use App\Infrastructure\Persistence\DbalTypeLinkReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalTypeTables;
use App\Infrastructure\Persistence\DbalValueHolders;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Infrastructure\Persistence\TypeTableNames;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

abstract class ObjectsConformanceTestCase extends ConformanceTestCase
{
    /** @var list<TypeName> */
    private array $defined = [];

    /** @var list<string> those that a test leaves on purpose */
    protected array $differences = [];

    /** Whatever a test did, the tables are those of the definitions. */
    protected function assertPostConditions(): void
    {
        self::assertSame($this->differences, $this->differences());
        self::assertSame([], $this->notFolded());
    }

    /** @return list<string> the texts beside which something else stands than they are folded to, in every table that is searched in */
    protected function notFolded(): array
    {
        $found = [];

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $name) {
            $table = $name->getUnqualifiedName()->getValue();

            if (!str_starts_with($table, 'data_')) {
                continue;
            }

            foreach ($this->connection->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
                $folded = $column->getObjectName()->getIdentifier()->getValue();

                if (!TypeTableNames::isFolded($folded)) {
                    continue;
                }

                $text = TypeTableNames::fieldOf($folded)->value;
                /** @var array{?string, ?string} $row */
                foreach ($this->connection->fetchAllNumeric(\sprintf('SELECT %s, %s FROM %s', $this->connection->quoteSingleIdentifier($text), $this->connection->quoteSingleIdentifier($folded), $table)) as $row) {
                    if ($row[1] !== ($row[0] === null ? null : self::folded($row[0]))) {
                        $found[] = \sprintf('%s.%s: %s is beside %s', $table, $text, $row[1] ?? 'nothing', $row[0] ?? 'nothing');
                    }
                }
            }
        }

        return $found;
    }

    protected static function folded(string $text): string
    {
        return new FoldedText(new TextValue($text, new TextMinLength(), new TextMaxLength()))->value;
    }

    /** @return list<string> between the tables and the definitions */
    protected function differences(): array
    {
        $found = [];

        foreach ($this->checkTypes()() as $type) {
            self::assertNotNull($type->findings);

            foreach ($type->findings as $finding) {
                $found[] = $finding->problem->name . ' ' . $finding->place;
            }
        }

        return $found;
    }

    /** @return list<string> the types with a migration that somebody has to look at, with its id */
    protected function blocked(): array
    {
        $blocked = [];

        foreach ($this->checkTypes()() as $type) {
            if ($type->blocked !== null) {
                $blocked[] = $type->name->value . ' ' . $type->blocked->id->value;
            }
        }

        return $blocked;
    }

    private function checkTypes(): CheckTypes
    {
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $migrations = new DbalMigrationRepository($this->connection, new MigrationDocuments(new TypeDefinitionParser()));

        return new CheckTypes(new DbalTablesInspector($this->connection), new DbalDefinitionLock($this->connection), $types, $migrations);
    }

    protected function tearDown(): void
    {
        $this->forget();
        parent::tearDown();
    }

    /** Every type there is, with its objects, and every profile. */
    protected function forget(): void
    {
        foreach ($this->defined as $name) {
            $this->dropTables($name);
        }

        $this->defined = [];
        $this->emptyTheSystemTables();
    }

    /** Through the service, so that it goes with the others. */
    protected function alsoDefined(TypeName $name): void
    {
        $this->defined[] = $name;
    }

    /** Those of every version, none before those that point at it. */
    protected function dropTables(TypeName $type): void
    {
        $names = array_map(static fn(OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(), $this->connection->createSchemaManager()->introspectTableNames());

        foreach (['v\d+_.+', 'v\d+', 'deletions', 'files', 'changes', 'migrated', 'owners', 'revisions', 'rejected', 'objects'] as $kind) {
            foreach (array_filter($names, static fn(string $name): bool => preg_match(\sprintf('/^data_%s_%s$/D', $type->value, $kind), $name) === 1) as $table) {
                $this->connection->executeStatement('DROP TABLE ' . $table);
            }
        }
    }

    /** @return array<string, array{array<string, bool>, list<string>, list<string>}> of each table the columns and whether they have to have a value, the indexes and the foreign keys */
    protected function tables(string $type): array
    {
        $tables = [];

        foreach ($this->names($type) as $name => $columns) {
            $table = $this->connection->createSchemaManager()->introspectTable(str_replace('data_', 'data_' . $type . '_', $name));
            $indexes = $keys = [];

            foreach ($table->getIndexes() as $index) {
                $indexes[] = implode(',', $index->getUnquotedColumns());
            }

            foreach ($table->getForeignKeys() as $key) {
                $keys[] = implode(',', $key->getUnquotedLocalColumns());
            }

            sort($indexes);
            $tables[$name] = [$columns, $indexes, $keys];
        }

        return $tables;
    }

    /** @return array<string, array<string, bool>> */
    protected function names(string $type): array
    {
        $schema = $this->connection->createSchemaManager();
        $names = [];

        foreach ($schema->introspectTableNames() as $table) {
            $name = $table->getUnqualifiedName()->getValue();

            if (!str_starts_with($name, 'data_' . $type . '_')) {
                continue;
            }

            $columns = [];

            foreach ($schema->introspectTable($name)->getColumns() as $column) {
                $columns[$column->getObjectName()->getIdentifier()->getValue()] = $column->getNotnull();
            }

            ksort($columns);
            $names[str_replace('data_' . $type . '_', 'data_', $name)] = $columns;
        }

        ksort($names);

        return $names;
    }

    protected function forgetType(string $type): void
    {
        $this->dropTables(new TypeName($type));
        $id = $this->type($type)->id->value;

        foreach (['migration_jobs' => 'type_id', 'type_references' => 'type_id', 'type_versions' => 'type_id', 'types' => 'id'] as $table => $column) {
            $this->connection->delete($table, [$column => $id]);
        }
    }

    protected function type(string $name): Type
    {
        return new DbalTypeRepository($this->connection, new TypeDefinitionParser())->find(new TypeName($name)) ?? self::fail('The type is not there.');
    }

    protected function contentOf(string $type, int $number): ?string
    {
        return self::repository($this->connection)->find($this->type($type), new ObjectId(self::id($number)))?->content?->toJson();
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array{equal: list<string>, sort?: string}> $lookups
     * @param list<list<string>> $unique
     */
    protected function define(string $name, array $fields, bool $versioned = false, bool $audited = false, bool $erasable = false, array $lookups = [], array $unique = []): Type
    {
        $definition = self::definitionOf($name, $fields, $versioned, $audited, $erasable, $lookups, unique: $unique);
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $this->defined[] = $definition->name;
        new DefineType(new DbalDefinitionLock($this->connection), $types, new DbalTypeTables($this->connection), new ReferencedTypes($types, new DbalReferrerReader($this->connection, $types)), new MockClock(), new RememberedChanges())($definition);

        return $types->find($definition->name) ?? self::fail('The type is not there.');
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array{equal: list<string>, sort?: string}> $lookups
     * @param list<list<string>> $unique
     */
    protected static function definitionOf(string $name, array $fields, bool $versioned = false, bool $audited = false, bool $erasable = false, array $lookups = [], string $description = 'A type.', array $unique = []): TypeDefinition
    {
        $fields = array_map(static fn(array $field): array => self::described(\is_array($field['fields'] ?? null) ? ['fields' => array_map(static fn(mixed $inner): array => self::described((array) $inner), $field['fields'])] + $field : $field), $fields);

        return new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => $description, 'fields' => $fields, 'versioned' => $versioned, 'audited' => $audited, 'erasable' => $erasable, 'lookups' => $lookups, 'unique' => $unique], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<mixed> $field
     *
     * @return array<mixed>
     */
    protected static function described(array $field): array
    {
        return $field + ['classification' => 'public', 'description' => 'A field.'];
    }

    protected function changeType(TypeDefinition $definition, ?Connection $connection = null, int $seconds = 5, ?GrowingTables $tables = null, ?TypeIndexes $indexes = null): Type
    {
        $connection ??= $this->connection;
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());
        new ChangeType(
            new GetType($types),
            new DbalDefinitionLock($connection, $seconds),
            $types,
            new ReferencedTypes($types, new DbalReferrerReader($connection, $types)),
            new DbalChangeReader($connection),
            $tables ?? new DbalGrowingTables($connection, $seconds),
            $indexes ?? new DbalTypeIndexes($connection),
            new FindAffectedProfiles(new DbalProfileRepository($connection, new AccessDocuments())),
            new MockClock('2026-12-31 10:00:00'),
            new RememberedChanges(),
        )($definition->name, $definition);

        return $types->find($definition->name) ?? self::fail('The type is not there.');
    }

    /** @param (callable(): void)|null $meanwhile what happens after the write found what is stored */
    protected function write(Connection $connection, string $type, int $number, string $json, string $caller = 'somebody', string $time = '12:00:00', ?callable $meanwhile = null, ?int $expected = null, ?ReferenceTargets $targets = null, ?ValueHolders $holders = null, bool $restore = false): bool
    {
        return new WriteObject(
            new GetType(new DbalTypeRepository($connection, new TypeDefinitionParser())),
            new DbalWriteTransaction($connection, 1),
            self::repository($connection),
            self::saveObject($connection, $targets, $holders),
            self::clock($time, $meanwhile),
        )(new TypeName($type), new ObjectId(self::id($number)), new ObjectDocument($json), new CallerIdentity($caller), $expected === null ? null : new ExpectedRevision($expected), $restore)->created;
    }

    /** @param (callable(): void)|null $meanwhile what happens after the object was found */
    protected function delete(Connection $connection, string $type, int $number, bool $erase = false, ?callable $meanwhile = null, ?ObjectRepository $objects = null): int
    {
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());

        return new DeleteObject(
            new GetType($types),
            new DbalWriteTransaction($connection, 1),
            $objects ?? self::repository($connection),
            self::deleteTogether($connection, $objects),
            self::clock('14:00:00', $meanwhile),
        )(new TypeName($type), new ObjectId(self::id($number)), $erase, new CallerIdentity('jan'))->value;
    }

    /** @return int the revision the object is at afterwards */
    protected function restore(string $type, int $number, int $revision, string $caller, string $time): int
    {
        return $this->restoring($type, $number, $revision, $caller, $time)->revision->value;
    }

    /** @param (callable(): void)|null $meanwhile what happens after the deletion was looked back at, and before the objects are locked */
    protected function restoring(string $type, int $number, int $revision, string $caller = 'somebody', string $time = '16:00:00', bool $withDeleted = false, ?callable $meanwhile = null): RestoredObject
    {
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $getType = new GetType($types);
        $revisions = new DbalRevisionReader($this->connection, new ObjectQueryCompiler($this->connection), $types);
        $memory = new DbalDeletionMemory($this->connection, $types);
        $fit = new FitRevision($revisions, $types);
        $lookBack = new LookBackAtDeletion($getType, $meanwhile === null ? $memory : new HookedMemory($memory, $meanwhile(...)), $revisions, $fit, self::reader($this->connection));
        $objects = self::repository($this->connection);
        $locks = new LockObjects($getType, $objects, new DbalReferenceTargets($this->connection), new LockingOrder(new DbalTypeLinkReader($this->connection)));
        $together = new RestoreTogether($getType, $lookBack, $fit, $locks, $objects, self::saveObjects($this->connection), new CheckValues(new DbalValueHolders($this->connection)));

        return new RestoreRevision(new GetVersionedType($getType), new DbalWriteTransaction($this->connection, 1), $objects, $fit, self::saveObject($this->connection), $together, $lookBack, new MockClock('2026-12-29 ' . $time . ' +01:00'))(
            new TypeName($type),
            new ObjectId(self::id($number)),
            new RevisionNumber($revision),
            new CallerIdentity($caller),
            null,
            $withDeleted,
        );
    }

    protected function fileReader(): DbalFileReader
    {
        return new DbalFileReader($this->connection, new ObjectQueryCompiler($this->connection), self::reader($this->connection), new DbalTypeRepository($this->connection, new TypeDefinitionParser()));
    }

    /** @param (callable(): void)|null $meanwhile what happens when somebody asks for the time */
    protected static function clock(string $time, ?callable $meanwhile): ClockInterface
    {
        return new class ('2026-12-29 ' . $time . ' +01:00', $meanwhile) implements ClockInterface {
            /** @param (callable(): void)|null $meanwhile */
            public function __construct(private readonly string $now, private readonly mixed $meanwhile) {}

            public function now(): \DateTimeImmutable
            {
                if ($this->meanwhile !== null) {
                    ($this->meanwhile)();
                }

                return new \DateTimeImmutable($this->now);
            }
        };
    }

    protected function listObjects(?ObjectReader $objects = null): ListObjects
    {
        return new ListObjects($this->visible(), $this->selections(), new ReadSelection($objects ?? self::reader($this->connection)));
    }

    protected function selections(): SelectionParser
    {
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());

        return new SelectionParser($this->visible(), new DbalReferrerReader($this->connection, $types));
    }

    protected function visible(): VisibleTypes
    {
        return new VisibleTypes(new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser())));
    }

    /** Of every type a test has defined. */
    protected function everybody(): Reader
    {
        return Readers::ofAll(...array_map(static fn(TypeName $name): string => $name->value, $this->defined));
    }

    protected static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }

    protected static function repository(Connection $connection): DbalObjectRepository
    {
        return new DbalObjectRepository($connection, self::reader($connection));
    }

    protected static function saveObject(Connection $connection, ?ReferenceTargets $targets = null, ?ValueHolders $holders = null): SaveObject
    {
        return new SaveObject(self::saveObjects($connection, $targets), $holders ?? new DbalValueHolders($connection));
    }

    /** @return int how often the database found that two waited for each other */
    protected function deadlocks(): int
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            // A connection reports what it met when it is idle, at most once a second.
            usleep(1_500_000);
            /** @var int|numeric-string $count */
            $count = $this->connection->fetchOne('SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()');

            return (int) $count;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            /** @var array{Variable_name: string, Value: numeric-string} $row */
            $row = $this->connection->fetchAssociative("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");

            return (int) $row['Value'];
        }

        return 0;
    }

    /** As if the others had not committed yet when somebody looked. */
    protected static function nobody(): ValueHolders
    {
        return new class implements ValueHolders {
            public function checks(Type $type): UniqueChecks
            {
                return new UniqueChecks();
            }

            public function holder(Type $type, ObjectId $id, ObjectContent $content, UniqueFields $fields): ?ObjectId
            {
                return null;
            }
        };
    }

    private static function saveObjects(Connection $connection, ?ReferenceTargets $targets = null, ?ObjectRepository $objects = null): SaveObjects
    {
        $files = new DbalFileRepository($connection);

        return new SaveObjects($objects ?? self::repository($connection), new CheckReferences($targets ?? new DbalReferenceTargets($connection), new LockingOrder(new DbalTypeLinkReader($connection))), new ClaimFiles($files), $files);
    }

    private static function deleteTogether(Connection $connection, ?ObjectRepository $objects = null): DeleteTogether
    {
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());
        $getType = new GetType($types);
        $objects ??= self::repository($connection);
        $locks = new LockObjects($getType, $objects, new DbalReferenceTargets($connection), new LockingOrder(new DbalTypeLinkReader($connection)));

        return new DeleteTogether($getType, $objects, new DbalReferrerReader($connection, $types), new DbalFormerOwnerReader($connection), new DbalFileRepository($connection), $locks, new DbalDeletionMemory($connection, $types));
    }

    /** @param (callable(): void)|null $meanwhile what happens after the objects were locked, and before they are read */
    protected function writeTogether(Connection $connection, string $json, ?callable $meanwhile = null, string $caller = 'somebody', ?ObjectRepository $objects = null, ?ValueHolders $holders = null): WrittenObjects
    {
        return new WriteObjects(
            new GetType(new DbalTypeRepository($connection, new TypeDefinitionParser())),
            new DbalWriteTransaction($connection, 1),
            $objects ?? self::repository($connection),
            self::deleteTogether($connection, $objects),
            self::saveObjects($connection, objects: $objects),
            new CheckValues($holders ?? new DbalValueHolders($connection)),
            self::clock('15:00:00', $meanwhile),
        )(new WritesDocuments()->parse($json), new CallerIdentity($caller));
    }

    protected static function reader(Connection $connection, int $seconds = 5): DbalObjectReader
    {
        return new DbalObjectReader($connection, new ObjectQueryCompiler($connection), $seconds);
    }

    protected function otherConnection(): Connection
    {
        return DriverManager::getConnection($this->connection->getParams());
    }
}
