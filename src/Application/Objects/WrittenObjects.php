<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, WrittenObject> in the order of the writes */
final readonly class WrittenObjects implements \IteratorAggregate
{
    /** @var list<WrittenObject> */
    private array $objects;

    public function __construct(WrittenObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->objects);
    }
}
