<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class MajorVersion
{
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new ValueNotValid('A major version is at least 1.');
        }
    }
}
