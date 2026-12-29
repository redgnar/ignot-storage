<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class MinorVersion
{
    public function __construct(public int $value)
    {
        if ($value < 0) {
            throw new ValueNotValid('A minor version is at least 0.');
        }
    }
}
