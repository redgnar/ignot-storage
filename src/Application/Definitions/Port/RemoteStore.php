<?php

declare(strict_types=1);

namespace App\Application\Definitions\Port;

use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;

/** A store that runs somewhere, seen from its management door. */
interface RemoteStore
{
    /**
     * @return \Generator<int, StoredType|StoredProfile> types by name, and then profiles by name
     *
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function definitions(): \Generator;
}
