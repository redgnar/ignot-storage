<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

final readonly class BooleanValue extends SimpleValue
{
    public function __construct(bool $answer)
    {
        parent::__construct($answer);
    }
}
