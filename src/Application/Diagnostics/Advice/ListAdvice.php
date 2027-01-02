<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Domain\Types\Lookup;

/** Either a lookup that makes a list fast, or why there is none. */
final readonly class ListAdvice
{
    /** @param string|null $condition the one that is in the way, without its value */
    private function __construct(public ?Lookup $lookup, public ?Obstacle $obstacle, public ?string $condition) {}

    public static function add(Lookup $lookup): self
    {
        return new self($lookup, null, null);
    }

    public static function none(Obstacle $obstacle, ?string $condition = null): self
    {
        return new self(null, $obstacle, $condition);
    }
}
