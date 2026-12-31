<?php

declare(strict_types=1);

namespace App\Application\Access\Port;

use App\Application\Access\ApplicationKey;

/** Who may use the management door, where any token can be asked for and everything be changed. */
interface TrustedCallers
{
    /** @param ApplicationKey|null $key null when the caller showed none */
    public function trust(?ApplicationKey $key): bool;
}
