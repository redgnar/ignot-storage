<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\ProfileName;

/** The message never says why, nor whether there was a token at all: whoever tries out tokens would learn which of them once existed. */
final class AccessTokenRefused extends \RuntimeException implements AccessRefusal
{
    public function __construct(public readonly RefusalReason $reason, public readonly ?ProfileName $profile = null, public readonly ?IssuerName $issuer = null)
    {
        parent::__construct('Reading needs a valid access token.');
    }
}
