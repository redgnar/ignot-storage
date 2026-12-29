<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

final readonly class IntegerValue extends FieldValue
{
    public function __construct(int $number)
    {
        parent::__construct($number);
    }
}
