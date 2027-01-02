<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\StoreAddress;

/** Makes the dry run of each migration of a plan that has nothing to wait for. */
final readonly class TryMigrations
{
    public function __construct(private RemoteStores $stores) {}

    /**
     * @return \Generator<int, TypeToMigrate|TriedMigration> what a dry run said, or the step that cannot be tried yet
     *
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function __invoke(StoreAddress $address, StorePlan $plan): \Generator
    {
        $store = $this->stores->at($address);

        foreach ($plan->steps as $step) {
            if ($step instanceof TypeToMigrate) {
                yield $step->canBeTried ? $step->tryIn($store) : $step;
            }
        }
    }
}
