<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use Ingot\Attribute\Constraints;

final class DecimalField extends Field
{
    /** SQLite keeps a decimal as a double, which is exact up to 15 significant digits. */
    public const int MAX_PRECISION = 15;

    /** Significant digits in total. */
    #[Constraints(minimum: 1, maximum: self::MAX_PRECISION)]
    public private(set) int $precision;

    /** Digits after the point. */
    #[Constraints(minimum: 0, maximum: self::MAX_PRECISION)]
    public private(set) int $scale;
}
