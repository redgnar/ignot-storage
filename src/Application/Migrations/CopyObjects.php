<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Access\VisibleType;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\Migrations\Port\MigrationTables;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Migrations\EmptiedFields;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;
use Psr\Clock\ClockInterface;

/** Copies the next objects of a type, all of them or none. */
final readonly class CopyObjects
{
    private const int AT_ONCE = 500;

    /** Their new contents are in the memory together, and are written by few statements. */
    private const int MAX_BYTES = ObjectContent::MAX_BYTES;

    /** Whoever abandons the migration waits for the end of a portion. */
    private const int MAX_SECONDS = 2;

    /** @param int $sharedAtOnce how many objects that share values fail in one transaction */
    public function __construct(
        private ObjectReader $objects,
        private OutsideChecks $outsideChecks,
        private MigrationTables $tables,
        private FailedObjectStore $failedObjects,
        private MigrationRepository $migrations,
        private WriteTransaction $transaction,
        private ClockInterface $clock,
        private int $sharedAtOnce = 5_000,
    ) {}

    public function __invoke(Migration $migration, Type $type, MigrationPlan $plan): void
    {
        $ids = $this->tables->next($type, $migration->place, self::AT_ONCE);
        // Nobody writes objects of the type, so they can be read before the transaction.
        $copy = \count($ids) === 0 ? null : $this->copy($type, $plan, $ids);
        // One object alone does not say it.
        $shared = $copy === null ? $this->tables->shared($plan->new, $migration->to(), $this->sharedAtOnce) : new FailedObjects();

        $this->transaction->run(function () use ($migration, $type, $plan, $copy, $shared): void {
            $held = $this->migrations->lock($migration->type, $migration->id);

            // It was abandoned meanwhile.
            if ($held?->isCopyingAfter($migration->place) !== true) {
                return;
            }

            if (\count($shared) > 0) {
                $this->failedObjects->add($migration, $shared);
                $held->reject(\count($shared));
            } elseif ($copy === null) {
                $held->finishCopying();
            } else {
                $this->tables->keep($type, $plan->new, $migration->to(), $copy->passed);
                $this->failedObjects->add($migration, $copy->failed);
                $held->advance($copy->last, \count($copy->passed), \count($copy->failed), $copy->emptied);
            }

            $this->migrations->save($held);
        });
    }

    private function copy(Type $type, MigrationPlan $plan, ObjectIds $ids): CopiedPortion
    {
        try {
            return $this->objects->snapshot(fn(ObjectSnapshot $snapshot): CopiedPortion => $this->copyFrom($snapshot, $type, $plan, $ids));
        } catch (QueryNotValid|ReadInterrupted $refusal) {
            // They are too much to be read together, but one object can always be read.
            return \count($ids) === 1 ? throw $refusal : $this->copy($type, $plan, $ids->first(intdiv(\count($ids), 2)));
        }
    }

    private function copyFrom(ObjectSnapshot $snapshot, Type $type, MigrationPlan $plan, ObjectIds $ids): CopiedPortion
    {
        $until = $this->clock->now()->modify(\sprintf('+%d seconds', self::MAX_SECONDS));
        [$last] = iterator_to_array($ids, false);
        $views = $snapshot->read(\count($ids) === 1 ? ObjectQuery::one(VisibleType::everything($type), $last) : ObjectQuery::named(VisibleType::everything($type), $type->definition->fields, $ids, Portion::MAX_CHARACTERS))->byId();
        $migrated = $passed = $failed = [];
        $emptied = EmptiedFields::none();
        $bytes = 0;

        foreach ($views as $id => $view) {
            if ($bytes >= self::MAX_BYTES || ($migrated !== [] && $this->clock->now() >= $until)) {
                break;
            }

            $migrated[$id] = $plan->apply($view->content);
            $bytes += $migrated[$id]->bytes;
            $last = $view->id;
        }

        $outside = ($this->outsideChecks)($type, $plan, $snapshot, $views, $migrated);

        foreach ($migrated as $id => $object) {
            $findings = [...$object->findings->errors, ...$outside->of($id)];

            if ($findings !== [] || $object->content === null) {
                $failed[] = new FailedObject($views[$id]->id, ErrorReport::of(...\array_slice($findings, 0, DryRunReport::FINDINGS_OF_ONE)));

                continue;
            }

            $passed[] = new CopiedObject($views[$id]->id, $views[$id]->revision, $views[$id]->changed, $object->content);

            foreach ($object->emptied as $path) {
                $emptied = $emptied->plus($path);
            }
        }

        return new CopiedPortion($last, new CopiedObjects(...$passed), new FailedObjects(...$failed), $emptied);
    }
}
