<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;

/** Both ends belong to it, and either can be missing. */
final readonly class ValueRange
{
    public function __construct(private ?OrderedValue $min, private ?OrderedValue $max) {}

    /**
     * @template T of OrderedValue
     *
     * @param T $value
     *
     * @return T
     *
     * @throws ValueNotValid
     */
    public function hold(OrderedValue $value): OrderedValue
    {
        if ($this->min !== null && $value->isBelow($this->min)) {
            throw new ValueNotValid(\sprintf('The value is below the lowest one allowed, which is %s.', $this->min->value));
        }

        if ($this->max?->isBelow($value) === true) {
            throw new ValueNotValid(\sprintf('The value is above the highest one allowed, which is %s.', $this->max->value));
        }

        return $value;
    }
}
