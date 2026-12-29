<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

/** @implements \IteratorAggregate<array-key, ObjectEvent> in the order they happened */
final readonly class ObjectEvents implements \IteratorAggregate
{
    /** @var array<ObjectEvent> */
    private array $events;

    public function __construct(ObjectEvent ...$events)
    {
        $this->events = $events;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->events);
    }
}
