<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

abstract readonly class FieldValue
{
    /** Compares only with a value of the same field. */
    abstract public function equals(self $other): bool;

    /** How many values it is, with those inside it. */
    public function size(): int
    {
        return 1;
    }

    /** As the field reads it. */
    abstract public function toJson(): mixed;
}
