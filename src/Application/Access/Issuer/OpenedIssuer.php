<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;

/** An issuer with its profiles as they are now. */
final readonly class OpenedIssuer
{
    /** @param \Closure(ProfileName): ?Profile $profile one of those the issuer may give, null when it is not there. Read from its document when it is asked for */
    public function __construct(public Issuer $issuer, private \Closure $profile) {}

    public function profile(ProfileName $name): ?Profile
    {
        return ($this->profile)($name);
    }
}
