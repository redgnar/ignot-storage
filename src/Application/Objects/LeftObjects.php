<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, LeftObject> */
final readonly class LeftObjects implements \IteratorAggregate
{
    /** @var list<LeftObject> */
    private array $objects;

    public function __construct(LeftObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->objects);
    }
}
