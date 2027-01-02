<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;

/** @implements \IteratorAggregate<int, ShownObject> */
final readonly class ShownObjects implements \Countable, \IteratorAggregate
{
    /** @var list<ShownObject> */
    private array $objects;

    /** @param bool $more whether others follow */
    public function __construct(public bool $more, ShownObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function of(ObjectId $id): ?ShownObject
    {
        return array_find($this->objects, static fn(ShownObject $one): bool => $one->view->id->value === $id->value);
    }

    public function last(): ?ShownObject
    {
        return array_last($this->objects);
    }

    public function count(): int
    {
        return \count($this->objects);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->objects);
    }
}
