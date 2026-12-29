<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

final readonly class EveryFilter implements ObjectFilter
{
    /** @var non-empty-list<ObjectFilter> */
    public array $filters;

    public function __construct(ObjectFilter $first, ObjectFilter ...$others)
    {
        $this->filters = [$first, ...array_values($others)];
    }
}
