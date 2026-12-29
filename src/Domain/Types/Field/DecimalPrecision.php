<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** Significant digits in total. */
#[Transparent]
final readonly class DecimalPrecision
{
    /** SQLite keeps a decimal as a double, which is exact up to 15 significant digits. */
    public const int MAX = 15;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $value,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('A precision is from 1 to %d.', self::MAX));
        }
    }
}
