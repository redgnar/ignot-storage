<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** Digits after the point. */
#[Transparent]
final readonly class DecimalScale
{
    public function __construct(
        #[Constraints(minimum: 0, maximum: DecimalPrecision::MAX)]
        public int $value,
    ) {
        if ($value < 0 || $value > DecimalPrecision::MAX) {
            throw new ValueNotValid(\sprintf('A scale is from 0 to %d.', DecimalPrecision::MAX));
        }
    }
}
