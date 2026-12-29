<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class PageSize
{
    public const int MAX = 100;

    public function __construct(public int $value)
    {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('A page has 1 to %d elements.', self::MAX));
        }
    }
}
