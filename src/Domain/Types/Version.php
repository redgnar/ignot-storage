<?php

declare(strict_types=1);

namespace App\Domain\Types;

final readonly class Version
{
    public function __construct(public Major $major, public Minor $minor) {}

    public static function first(): self
    {
        return new self(new Major(1), new Minor(0));
    }

    public function toString(): string
    {
        return $this->major->value . '.' . $this->minor->value;
    }
}
