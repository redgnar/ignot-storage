<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What a parameter stands for, as it was sent. The field it is compared with reads it. */
final readonly class GivenValue
{
    public function __construct(public ParameterName $parameter, public string|int|float|bool $value) {}
}
