<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\KeyId;

/** The key a token says it is signed with. Only for finding it: nothing is proven yet. */
final readonly class NamedKey
{
    public function __construct(public IssuerIdentifier $issuer, public KeyId $key) {}
}
