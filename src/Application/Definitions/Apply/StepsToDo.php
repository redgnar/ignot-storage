<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

/** @implements \IteratorAggregate<int, StepToDo> */
final readonly class StepsToDo implements \Countable, \IteratorAggregate
{
    /** @var list<StepToDo> */
    private array $all;

    public function __construct(StepToDo ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, StepToDo> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
