<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\AccessToken;
use App\Domain\Access\Profile;

/** A token with its profile as it is now. */
final readonly class OpenedAccess
{
    public function __construct(public AccessToken $token, public Profile $profile) {}
}
