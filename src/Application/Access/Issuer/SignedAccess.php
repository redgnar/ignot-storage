<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Domain\Access\AccessGrant;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Profile;

/** What a signed token stands for, with its profile as it is now. */
final readonly class SignedAccess
{
    public function __construct(public IssuerName $issuer, public AccessGrant $grant, public Profile $profile) {}
}
