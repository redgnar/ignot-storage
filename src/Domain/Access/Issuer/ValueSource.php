<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Access\GivenValue;
use App\Domain\Access\ParameterName;

/** Where the value of a parameter comes from: a claim of the token, or a value the issuer cannot change. */
final readonly class ValueSource
{
    public function __construct(public ParameterName $parameter, public GivenValue|ClaimName $from) {}
}
