<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class IntegerValue extends OrderedValue
{
    public function __construct(int $value)
    {
        parent::__construct($value, $value);
    }
}
