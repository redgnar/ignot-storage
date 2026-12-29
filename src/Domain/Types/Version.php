<?php

declare(strict_types=1);

namespace App\Domain\Types;

final readonly class Version
{
    public function __construct(public int $major, public int $minor) {}

    public static function first(): self
    {
        return new self(1, 0);
    }

    public function toString(): string
    {
        return $this->major . '.' . $this->minor;
    }
}
