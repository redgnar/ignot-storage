<?php

declare(strict_types=1);

namespace App\Application\Definitions\Port;

use App\Application\Definitions\StoreAddress;

interface RemoteStores
{
    /** Asks nothing of it yet. */
    public function at(StoreAddress $address): RemoteStore;
}
