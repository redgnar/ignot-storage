<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

abstract readonly class OrderedValue extends FieldValue
{
    /** Compares only with a value of the same kind. */
    public function isBelow(self $other): bool
    {
        return $this->order() < $other->order();
    }

    /** What the order goes by: a written date sorts as it is. */
    protected function order(): string|int|float
    {
        return \is_bool($this->value) ? (int) $this->value : $this->value;
    }
}
