<?php

declare(strict_types=1);

namespace App\Application\Metrics;

final readonly class RouteName
{
    private function __construct(public string $value) {}

    public static function of(string $name): self
    {
        return new self($name);
    }

    /** For an address that leads nowhere: the address itself is never kept. */
    public static function none(): self
    {
        return new self('');
    }
}
