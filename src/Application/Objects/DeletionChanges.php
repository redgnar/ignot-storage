<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, DeletionChange> */
final readonly class DeletionChanges implements \IteratorAggregate
{
    /** @var list<DeletionChange> */
    private array $changes;

    public function __construct(DeletionChange ...$changes)
    {
        $this->changes = array_values($changes);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->changes);
    }
}
