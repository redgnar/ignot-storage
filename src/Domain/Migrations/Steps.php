<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

/** @implements \IteratorAggregate<int, Step> */
final readonly class Steps implements \Countable, \IteratorAggregate
{
    public const int MAX = 1000;

    /** @var list<Step> */
    private array $steps;

    public function __construct(Step ...$steps)
    {
        $this->steps = array_values($steps);
    }

    public function count(): int
    {
        return \count($this->steps);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->steps);
    }
}
