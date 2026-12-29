<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, ObjectChange> */
final readonly class ObjectChanges implements \Countable, \IteratorAggregate
{
    /** @var list<ObjectChange> */
    private array $changes;

    public function __construct(ObjectChange ...$changes)
    {
        $this->changes = array_values($changes);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->changes, 0, $size->value));
    }

    public function last(): ?ObjectChange
    {
        return array_last($this->changes);
    }

    public function count(): int
    {
        return \count($this->changes);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->changes);
    }
}
