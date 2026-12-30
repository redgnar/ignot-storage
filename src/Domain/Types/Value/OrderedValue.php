<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

abstract readonly class OrderedValue extends SimpleValue
{
    /** @param string|int|float $order what the order goes by: a written date sorts as it is */
    protected function __construct(string|int $value, private string|int|float $order)
    {
        parent::__construct($value);
    }

    /** Compares only with a value of the same kind. */
    public function isBelow(self $other): bool
    {
        return $this->order < $other->order;
    }
}
