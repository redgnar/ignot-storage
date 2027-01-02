<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\Exception\MigrationDoesNotPass;
use App\Application\Definitions\Exception\MigrationStopped;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStore;

/** A step of a plan with everything its request needs. */
interface StepToDo
{
    /**
     * It is done when the generator has come to its end.
     *
     * @return \Generator<int, TriedMigration|RunningMigration> what whoever waits may want to know, also again and again
     *
     * @throws MigrationDoesNotPass
     * @throws MigrationStopped
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function doIn(RemoteStore $store): \Generator;
}
