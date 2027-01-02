<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\Exception\MigrationDoesNotPass;
use App\Application\Definitions\Exception\MigrationStopped;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\StoreAddress;

/** Makes the requests of a plan, one after the other. Whoever stops it leaves what is done done, and plans again. */
final readonly class ApplyPlan
{
    public function __construct(private RemoteStores $stores) {}

    /**
     * @return \Generator<int, StepToDo|TriedMigration|RunningMigration> each step before it is done, and what it says meanwhile
     *
     * @throws MigrationDoesNotPass
     * @throws MigrationStopped
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function __invoke(StoreAddress $address, StorePlan $plan): \Generator
    {
        $store = $this->stores->at($address);

        foreach ($plan->steps as $step) {
            yield $step;
            yield from $step->doIn($store);
        }
    }
}
