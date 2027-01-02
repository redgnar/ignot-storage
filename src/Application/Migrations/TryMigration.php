<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\Objects\PagePosition;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

/** Makes the steps with the first objects of a type, and keeps nothing but the report. */
final readonly class TryMigration
{
    public const int MAX_OBJECTS = 10_000;

    /** A worker answers nobody else meanwhile. */
    public const int MAX_SECONDS = 10;

    public const int PORTION = 20;

    public function __construct(
        private GetType $getType,
        private PlanMigration $planMigration,
        private ObjectReader $objects,
        private OutsideChecks $outsideChecks,
        private FindAffectedProfiles $affectedProfiles,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TypeNotFound
     * @throws UnexpectedVersion
     * @throws MigrationNotValid
     * @throws ReadInterrupted
     */
    public function __invoke(TypeName $name, MigrationRequest $request, ?ExpectedVersion $expected = null): DryRunReport
    {
        $until = $this->clock->now()->modify(\sprintf('+%d seconds', self::MAX_SECONDS));
        $type = ($this->getType)($name);
        $expected?->check($type->version);
        $plan = ($this->planMigration)($type, $request);
        $report = new DryRunReport(($this->affectedProfiles)($plan->former, $plan->new, $plan->succession(), $type->beginnings, $type->beginningsAfter($plan->new, $plan->succession())));
        $portion = new Portion(null, true);

        while ($portion->more && $report->lookedAt() < self::MAX_OBJECTS && $this->clock->now() < $until) {
            $portion = $this->portion($type, $plan, $report, $portion->last, self::PORTION, $until);
        }

        if ($portion->more) {
            $report->stopBeforeTheEnd();
        }

        return $report;
    }

    /** @throws ReadInterrupted */
    private function portion(Type $type, MigrationPlan $plan, DryRunReport $report, ?ObjectId $after, int $size, \DateTimeImmutable $until): Portion
    {
        try {
            return $this->objects->snapshot(function (ObjectSnapshot $snapshot) use ($type, $plan, $report, $after, $size, $until): Portion {
                $all = VisibleType::everything($type);
                $found = $snapshot->ids(ObjectQuery::page($all, $type->definition->fields, null, new ObjectSort(), new PageSize($size + 1), $after === null ? null : new PagePosition(null, $after)));
                $ids = $found->first($size);
                $byId = match (\count($ids)) {
                    0 => [],
                    1 => $snapshot->read(ObjectQuery::one($all, iterator_to_array($ids, false)[0]))->byId(),
                    default => $snapshot->read(ObjectQuery::named($all, $type->definition->fields, $ids, Portion::MAX_CHARACTERS))->byId(),
                };
                $migrated = [];
                $bytes = 0;
                $last = $after;

                foreach ($byId as $id => $view) {
                    if ($bytes >= ObjectContent::MAX_BYTES || $this->clock->now() >= $until) {
                        break;
                    }

                    $migrated[$id] = $plan->apply($view->content);
                    $bytes += $migrated[$id]->bytes;
                    $last = $view->id;
                }

                $outside = ($this->outsideChecks)($type, $plan, $snapshot, $byId, $migrated);

                foreach ($migrated as $id => $object) {
                    $report->add($byId[$id]->id, $object, $outside->of($id));
                }

                return new Portion($last, \count($found) > $size || \count($migrated) < \count($byId));
            });
        } catch (QueryNotValid $refusal) {
            // These objects are too much to be read together, but one object can always be read.
            return $size === 1 ? throw $refusal : $this->portion($type, $plan, $report, $after, intdiv($size, 2), $until);
        }
    }
}
