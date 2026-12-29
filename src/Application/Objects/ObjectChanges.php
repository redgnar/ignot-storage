<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, ObjectChange> */
final readonly class ObjectChanges implements \IteratorAggregate
{
    /** @var list<ObjectChange> */
    private array $changes;

    public function __construct(ObjectChange ...$changes)
    {
        $this->changes = array_values($changes);
    }

    public function last(): ?ObjectChange
    {
        return array_last($this->changes);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->changes);
    }
}
