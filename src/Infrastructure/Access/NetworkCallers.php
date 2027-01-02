<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Application\Access\Port\TrustedCallers;
use App\Application\Access\TrustedCaller;

/** Believes everybody: only the network keeps others from the management door. */
final readonly class NetworkCallers implements TrustedCallers
{
    public function recognize(?ApplicationKey $key): TrustedCaller
    {
        return new TrustedCaller(null);
    }
}
