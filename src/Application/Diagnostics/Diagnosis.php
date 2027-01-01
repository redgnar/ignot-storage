<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Advice\TypeAdvice;

final readonly class Diagnosis
{
    /**
     * @param list<Trouble> $troubles
     * @param list<TypeAdvice> $types
     */
    public function __construct(public \DateTimeImmutable $at, public array $troubles, public array $types) {}

    public function works(): bool
    {
        return $this->troubles === [];
    }
}
