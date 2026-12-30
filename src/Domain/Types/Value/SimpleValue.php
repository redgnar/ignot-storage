<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

abstract readonly class SimpleValue extends FieldValue
{
    /** @param string|int|bool $value its written form: two values of one field are the same when theirs are */
    protected function __construct(public string|int|bool $value) {}

    public function equals(FieldValue $other): bool
    {
        return $other instanceof self && $this->value === $other->value;
    }

    public function toJson(): string|int|float|bool
    {
        return $this->value;
    }
}
