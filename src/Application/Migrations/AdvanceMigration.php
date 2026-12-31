<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\Migrations\Port\MigrationTables;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\GetType;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;

/** Does the next thing a migration needs. Whatever breaks off is done again from its beginning. */
final readonly class AdvanceMigration
{
    public function __construct(
        private GetType $getType,
        private FormulaReader $formulas,
        private MigrationTables $tables,
        private FailedObjectStore $failedObjects,
        private MigrationRepository $migrations,
        private WriteTransaction $transaction,
        private LostTargets $lostTargets,
        private CopyObjects $copyObjects,
        private SwitchVersion $switchVersion,
        private RemoveLeftTables $removeLeftTables,
    ) {}

    /** Needs the lock of the migrations of the type. */
    public function __invoke(Migration $migration): void
    {
        match ($migration->state) {
            MigrationState::Waiting => $this->begin($migration),
            MigrationState::Copying => ($this->copyObjects)($migration, ($this->getType)($migration->type), $this->plan($migration)),
            MigrationState::Completing => $this->complete($migration),
            MigrationState::Switched, MigrationState::Abandoned => ($this->removeLeftTables)($migration->type, $migration->id),
            MigrationState::Blocked => null,
        };
    }

    private function begin(Migration $migration): void
    {
        $type = ($this->getType)($migration->type);
        $plan = $this->plan($migration);
        $this->tables->prepare($type, $plan->new, $migration->to());
        $this->failedObjects->startOver($migration);
        // What is deleted from here on may already have been found.
        $newest = $this->lostTargets->newest(LostTargets::types($plan));
        $total = $this->tables->count($type, $type->version->major);

        $this->transaction->run(function () use ($migration, $type, $plan, $total, $newest): void {
            $held = $this->migrations->lock($migration->type, $migration->id);

            if ($held?->state === MigrationState::Waiting) {
                $this->tables->keepDeleted($type, $plan->new, $migration->to());
                $held->begin($total, $newest);
                $this->migrations->save($held);
            }
        });
    }

    private function complete(Migration $migration): void
    {
        $plan = $this->plan($migration);

        if (!$this->tables->complete($plan->new, $migration->to())) {
            ($this->switchVersion)($migration, $plan);
        }
    }

    private function plan(Migration $migration): MigrationPlan
    {
        return MigrationPlan::of(($this->getType)($migration->type)->definition, $this->migrations->requestOf($migration), $this->formulas);
    }
}
