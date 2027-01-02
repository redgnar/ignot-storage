<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** @implements \IteratorAggregate<int, WantedType> */
final readonly class WantedTypes implements \IteratorAggregate
{
    /** @var list<WantedType> */
    private array $types;

    public function __construct(WantedType ...$types)
    {
        $this->types = array_values($types);
    }

    /** @return \ArrayIterator<int, WantedType> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->types);
    }
}
