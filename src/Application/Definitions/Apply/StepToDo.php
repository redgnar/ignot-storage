<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStore;

/** A step of a plan with everything its request needs. */
interface StepToDo
{
    /**
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function doIn(RemoteStore $store): void;
}
