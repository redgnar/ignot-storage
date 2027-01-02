<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/** @implements \IteratorAggregate<int, ChangedObject> in the order they are saved */
final readonly class ChangedObjects implements \IteratorAggregate
{
    /** @var list<ChangedObject> */
    private array $objects;

    public function __construct(ChangedObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function keys(): ObjectKeys
    {
        return new ObjectKeys(...array_map(static fn(ChangedObject $one): ObjectKey => new ObjectKey($one->type->definition->name, $one->id), $this->objects));
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->objects);
    }
}
