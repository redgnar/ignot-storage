<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Application\Access\Port\TrustedCallers;

/** Believes everybody: only the network keeps others from the management door. */
final readonly class NetworkCallers implements TrustedCallers
{
    public function trust(?ApplicationKey $key): bool
    {
        return true;
    }
}
