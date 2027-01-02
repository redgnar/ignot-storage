<?php

declare(strict_types=1);

namespace App\Application\Migrations;

/** @implements \IteratorAggregate<int, FindingCount> */
final readonly class FindingCounts implements \Countable, \IteratorAggregate
{
    /** @var list<FindingCount> */
    private array $all;

    public function __construct(FindingCount ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, FindingCount> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
