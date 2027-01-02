<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer\Port;

use App\Application\Access\Issuer\OpenedIssuer;
use App\Domain\Access\Issuer\IssuerIdentifier;

/** Asked with every read that brings a signed token, so it takes one query. */
interface IssuerReader
{
    public function find(IssuerIdentifier $identifier): ?OpenedIssuer;
}
