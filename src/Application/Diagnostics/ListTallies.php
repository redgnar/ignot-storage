<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

/** @implements \IteratorAggregate<int, ListTally> */
final readonly class ListTallies implements \Countable, \IteratorAggregate
{
    /** @var list<ListTally> */
    private array $all;

    public function __construct(ListTally ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, ListTally> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
