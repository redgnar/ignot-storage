<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleTypes;
use App\Application\Migrations\AbandonMigration;
use App\Application\Migrations\AdvanceMigration;
use App\Application\Migrations\CopyObjects;
use App\Application\Migrations\Formula\FormulaParser;
use App\Application\Migrations\GetMigration;
use App\Application\Migrations\ListFailedObjects;
use App\Application\Migrations\LostTargets;
use App\Application\Migrations\MigrationProgress;
use App\Application\Migrations\OutsideChecks;
use App\Application\Migrations\PlanMigration;
use App\Application\Migrations\RemoveLeftTables;
use App\Application\Migrations\RunMigrations;
use App\Application\Migrations\StartMigration;
use App\Application\Migrations\SwitchVersion;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Application\Types\ReferencedTypes;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalDefinitionSwitch;
use App\Infrastructure\Persistence\DbalFailedObjectStore;
use App\Infrastructure\Persistence\DbalFileRepository;
use App\Infrastructure\Persistence\DbalMigrationLock;
use App\Infrastructure\Persistence\DbalMigrationRepository;
use App\Infrastructure\Persistence\DbalMigrationTables;
use App\Infrastructure\Persistence\DbalObjectReader;
use App\Infrastructure\Persistence\DbalReferenceTargets;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\Connection;
use Ingot\Error\MappingError;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/** Everything about migrations, on one connection. */
final readonly class Migrator
{
    public DbalTypeRepository $types;
    public DbalMigrationRepository $migrations;
    public DbalMigrationTables $tables;
    private GetType $getType;
    private DbalWriteTransaction $transaction;
    private DbalDefinitionLock $lock;
    private RemoveLeftTables $removeLeftTables;
    private ReferencedTypes $referencedTypes;

    public function __construct(private Connection $connection, private ClockInterface $clock = new MockClock('2026-12-31 10:00:00'), private int $seconds = 5)
    {
        $parser = new TypeDefinitionParser();
        $this->types = new DbalTypeRepository($connection, $parser);
        $this->migrations = new DbalMigrationRepository($connection, new MigrationDocuments($parser));
        $this->tables = new DbalMigrationTables($connection, $seconds);
        $this->getType = new GetType($this->types);
        $this->transaction = new DbalWriteTransaction($connection, 1);
        $this->lock = new DbalDefinitionLock($connection, $seconds);
        $this->referencedTypes = new ReferencedTypes($this->types, new DbalReferrerReader($connection, $this->types));
        $this->removeLeftTables = new RemoveLeftTables($this->getType, $this->lock, $this->migrations, $this->tables, new DbalFileRepository($connection), $this->transaction, $clock);
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<array<string, array<string, string>>> $steps
     */
    public function start(array $definition, array $steps): MigrationId
    {
        $request = new MigrationDocuments(new TypeDefinitionParser())->parse(json_encode(['definition' => $definition, 'steps' => $steps], \JSON_THROW_ON_ERROR));

        return new StartMigration($this->getType, new PlanMigration(new FormulaParser(), $this->referencedTypes), $this->lock, new DbalDefinitionSwitch($this->connection, $this->seconds), $this->types, $this->migrations, $this->clock, new RememberedChanges())($request->definition->name, $request);
    }

    /** @return \Generator<int, MigrationProgress> */
    public function steps(): \Generator
    {
        $files = new DbalFileRepository($this->connection);
        $failed = new DbalFailedObjectStore($this->connection);
        $targets = new DbalReferenceTargets($this->connection);
        $lost = new LostTargets($this->getType, new DbalChangeReader($this->connection), $targets, new DbalReferrerReader($this->connection, $this->types));

        return new RunMigrations($this->migrations, new DbalMigrationLock($this->connection), new AdvanceMigration(
            $this->getType,
            new FormulaParser(),
            $this->tables,
            $failed,
            $this->migrations,
            $this->transaction,
            $lost,
            new CopyObjects(new DbalObjectReader($this->connection, new ObjectQueryCompiler($this->connection)), new OutsideChecks($targets), $this->tables, $failed, $this->migrations, $this->transaction, $this->clock, 2),
            new SwitchVersion($this->getType, $this->lock, new DbalDefinitionSwitch($this->connection, $this->seconds), $this->referencedTypes, $lost, $this->tables, $failed, $files, $this->types, $this->migrations, $this->transaction, $this->clock),
            $this->removeLeftTables,
        ), $this->clock)();
    }

    /** All that is waiting, as one run of the command does it. */
    public function run(): void
    {
        foreach ($this->steps() as $progress) {
            if ($progress->failure !== null) {
                throw $progress->failure;
            }
        }
    }

    public function abandon(string $type, MigrationId $id): void
    {
        new AbandonMigration($this->getType, $this->transaction, $this->migrations, $this->types, new DbalMigrationLock($this->connection), $this->removeLeftTables, $this->clock, new RememberedChanges())(new TypeName($type), $id);
    }

    public function find(string $type, MigrationId $id): Migration
    {
        return new GetMigration($this->getType, $this->migrations)(new TypeName($type), $id);
    }

    /** @return array<int, list<string>> what is wrong with each object, by its number */
    public function failures(string $type, MigrationId $id): array
    {
        $failures = [];
        $after = null;

        do {
            $page = new ListFailedObjects(new VisibleTypes($this->getType), new GetMigration($this->getType, $this->migrations), new DbalFailedObjectStore($this->connection))(Readers::ofAll($type), new TypeName($type), $id, new PageSize(2), $after);

            foreach ($page->objects as $one) {
                $failures[(int) substr($one->id->value, -12)] = array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $one->findings->errors);
            }

            $after = $page->next;
        } while ($after !== null);

        return $failures;
    }
}
