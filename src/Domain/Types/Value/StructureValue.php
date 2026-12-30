<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;

/** A structure without any value is no value. */
final readonly class StructureValue extends FieldValue
{
    public function __construct(public FieldValues $values)
    {
        if ($values->areNone()) {
            throw new ValueNotValid('A structure has at least one value.');
        }
    }

    public function equals(FieldValue $other): bool
    {
        return $other instanceof self && $this->values->changedSince($other->values)->areNone();
    }

    public function size(): int
    {
        return 1 + $this->values->size();
    }

    public function toJson(): \stdClass
    {
        return $this->values->toJson();
    }
}
