<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

/** @implements \IteratorAggregate<int, ParameterUse> */
final readonly class ParameterUses implements \IteratorAggregate
{
    /** @var list<ParameterUse> */
    private array $uses;

    public function __construct(ParameterUse ...$uses)
    {
        $this->uses = array_values($uses);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->uses);
    }
}
