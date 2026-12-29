<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\DecimalPrecision;
use App\Domain\Types\Field\DecimalScale;

/** Written with every digit of its scale. */
final readonly class DecimalValue extends OrderedValue
{
    public function __construct(float $number, DecimalPrecision $precision, DecimalScale $scale)
    {
        $digits = \sprintf('%.' . $scale->value . 'F', $number);

        if ((float) $digits !== $number) {
            throw new ValueNotValid(\sprintf('The number has more than %d digits after the point.', $scale->value));
        }

        if (abs($number) >= 10 ** ($precision->value - $scale->value)) {
            throw new ValueNotValid(\sprintf('The number has more than %d digits before the point.', $precision->value - $scale->value));
        }

        parent::__construct($digits, $number);
    }

    public function toJson(): float
    {
        return (float) $this->value;
    }
}
