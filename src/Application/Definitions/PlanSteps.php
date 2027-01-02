<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** @implements \IteratorAggregate<int, PlanStep> */
final readonly class PlanSteps implements \Countable, \IteratorAggregate
{
    /** @var list<PlanStep> */
    private array $all;

    public function __construct(PlanStep ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, PlanStep> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
