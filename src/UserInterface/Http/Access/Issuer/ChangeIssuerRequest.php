<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;

/** Who changes an issuer, and what they have seen of it. */
final readonly class ChangeIssuerRequest
{
    public function __construct(public CallerIdentity $caller, public ?ExpectedRevision $expected) {}
}
