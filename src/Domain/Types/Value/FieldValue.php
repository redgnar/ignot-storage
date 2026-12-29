<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

/** Two values of one field are the same when their written forms are. */
abstract readonly class FieldValue
{
    protected function __construct(public string|int|bool $value) {}

    /** As the field reads it. */
    public function toJson(): string|int|float|bool
    {
        return $this->value;
    }
}
