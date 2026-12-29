<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DecimalValue;
use Ingot\Attribute\Transparent;

/** The end of a range, which the precision and the scale of the field turn into a value. */
#[Transparent]
final readonly class DecimalLimit
{
    public float $value;

    public function __construct(float $value)
    {
        // Two definitions that differ only in the sign of a zero are the same.
        $this->value = $value + 0.0;
    }

    public function in(DecimalPrecision $precision, DecimalScale $scale): DecimalValue
    {
        return new DecimalValue($this->value, $precision, $scale);
    }
}
