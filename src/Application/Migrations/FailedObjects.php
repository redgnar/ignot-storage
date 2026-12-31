<?php

declare(strict_types=1);

namespace App\Application\Migrations;

/** @implements \IteratorAggregate<int, FailedObject> */
final readonly class FailedObjects implements \Countable, \IteratorAggregate
{
    /** @var list<FailedObject> */
    private array $objects;

    public function __construct(FailedObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function count(): int
    {
        return \count($this->objects);
    }

    public function last(): ?FailedObject
    {
        return array_last($this->objects);
    }

    /** @return \ArrayIterator<int, FailedObject> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->objects);
    }
}
