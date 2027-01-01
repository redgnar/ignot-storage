<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Exception\TargetsDeleted;
use App\Application\Migrations\Port\DefinitionSwitch;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\Migrations\Port\MigrationTables;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\ReferencedTypes;
use App\Domain\Files\FileRepository;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Type;
use App\Domain\Types\TypeNames;
use App\Domain\Types\TypeRepository;
use Ingot\Error\MappingError;
use Psr\Clock\ClockInterface;

/** Makes the new version the active one, or says why that is not possible any more. */
final readonly class SwitchVersion
{
    public function __construct(
        private GetType $getType,
        private DefinitionLock $lock,
        private DefinitionSwitch $switch,
        private ReferencedTypes $referencedTypes,
        private LostTargets $lostTargets,
        private MigrationTables $tables,
        private FailedObjectStore $failedObjects,
        private FileRepository $files,
        private TypeRepository $types,
        private MigrationRepository $migrations,
        private WriteTransaction $transaction,
        private ClockInterface $clock,
    ) {}

    /** @throws DefinitionLockTaken */
    public function __invoke(Migration $migration, MigrationPlan $plan): void
    {
        $this->lock->holdForLong(function () use ($migration, $plan): void {
            $obstacle = $this->obstacle($migration, $plan);

            if ($obstacle !== null) {
                $this->block($migration, $obstacle, new FailedObjects());

                return;
            }

            try {
                // Most of the changes are looked through before anybody has to wait.
                $newest = $this->lostTargets->newest(LostTargets::types($plan));
                $this->refuseLost($migration->watched, $this->migrated($migration, $plan), $plan);
                $this->switch->run(fn() => $this->switch($migration, $plan, $newest));
            } catch (TargetsDeleted $refusal) {
                $this->block($migration, $refusal->getMessage(), $refusal->objects);
            }
        });
    }

    private function obstacle(Migration $migration, MigrationPlan $plan): ?string
    {
        $type = ($this->getType)($migration->type);
        $copied = $this->tables->count($type, $migration->to());

        if ($copied !== $this->tables->count($type, $migration->from->major)) {
            return \sprintf('Only %d objects are in the new tables.', $copied);
        }

        try {
            // Other types can have changed since the migration was started.
            $this->referencedTypes->check($plan->new);
            $this->referencedTypes->checkDependents($plan->new);
        } catch (DefinitionNotValid $refusal) {
            return implode(' ', array_map(static fn(MappingError $one): string => $one->message, $refusal->findings->errors));
        }

        return null;
    }

    /** @throws TargetsDeleted */
    private function switch(Migration $migration, MigrationPlan $plan, WatchedChanges $newest): void
    {
        $held = $this->migrations->lock($migration->type, $migration->id);

        // It was abandoned meanwhile.
        if ($held?->state !== MigrationState::Completing) {
            return;
        }

        $now = $this->clock->now();
        $moves = $plan->fileMoves();

        // It can take long, and nobody waits for it before the types are closed.
        if (\count($moves) > 0) {
            $this->files->move(($this->getType)($held->type), $moves, $now);
        }

        $this->switch->close(new TypeNames($held->type, ...LostTargets::types($plan)));
        $type = $this->migrated($held, $plan);
        $this->refuseLost($newest, $type, $plan);
        $this->types->save($type);
        $held->switchOver($now);
        $this->migrations->save($held);
    }

    private function migrated(Migration $migration, MigrationPlan $plan): Type
    {
        $type = ($this->getType)($migration->type);
        $type->migrateTo($plan->new, $plan->succession(), $this->clock->now());

        return $type;
    }

    /** @throws TargetsDeleted */
    private function refuseLost(WatchedChanges $since, Type $migrated, MigrationPlan $plan): void
    {
        $lost = $this->lostTargets->since($since, $migrated, $plan);

        if (\count($lost) > 0) {
            throw new TargetsDeleted($lost);
        }
    }

    private function block(Migration $migration, string $obstacle, FailedObjects $failed): void
    {
        $this->transaction->run(function () use ($migration, $obstacle, $failed): void {
            $held = $this->migrations->lock($migration->type, $migration->id);

            if ($held?->state === MigrationState::Completing) {
                $held->block($obstacle, \count($failed));
                $this->failedObjects->add($held, $failed);
                $this->migrations->save($held);
            }
        });
    }
}
