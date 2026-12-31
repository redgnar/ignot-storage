<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/**
 * Objects that do not point at each other, so that they can be written in any order.
 *
 * @implements \IteratorAggregate<int, NewObject>
 */
final readonly class Batch implements \Countable, \IteratorAggregate
{
    /** @var list<NewObject> */
    private array $objects;

    public function __construct(NewObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function at(int $number): NewObject
    {
        return $this->objects[$number] ?? throw new \OutOfRangeException(\sprintf('No object %d in the batch.', $number));
    }

    public function count(): int
    {
        return \count($this->objects);
    }

    /** @return \Iterator<int, NewObject> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->objects);
    }
}
