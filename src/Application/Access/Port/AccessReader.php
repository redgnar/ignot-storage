<?php

declare(strict_types=1);

namespace App\Application\Access\Port;

use App\Application\Access\OpenedAccess;
use App\Domain\Access\AccessTokenHash;

/** Asked with every read, so it takes one query. */
interface AccessReader
{
    /** Also of a token that has ended. */
    public function find(AccessTokenHash $hash): ?OpenedAccess;
}
