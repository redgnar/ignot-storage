<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

/** @implements \IteratorAggregate<int, DifferenceText> */
final readonly class DifferenceTexts implements \Countable, \IteratorAggregate
{
    /** @var list<DifferenceText> */
    private array $all;

    public function __construct(DifferenceText ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, DifferenceText> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
