<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;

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

    /** The objects they are about, each once. */
    public function ids(): ObjectIds
    {
        return new ObjectIds(...array_map(static fn(ObjectChange $change): ObjectId => $change->id, $this->changes));
    }

    /** Whether no later one is about the same object. */
    public function isLastOfItsObject(ObjectChange $change): bool
    {
        return array_find(array_reverse($this->changes), static fn(ObjectChange $one): bool => $one->id->value === $change->id->value) === $change;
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
