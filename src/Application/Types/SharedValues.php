<?php

declare(strict_types=1);

namespace App\Application\Types;

/** @implements \IteratorAggregate<int, SharedValue> */
final readonly class SharedValues implements \Countable, \IteratorAggregate
{
    /** How many are named. */
    public const int MAX = 10;

    /** @var list<SharedValue> */
    private array $values;

    public function __construct(SharedValue ...$values)
    {
        $this->values = array_values($values);
    }

    public function count(): int
    {
        return \count($this->values);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->values);
    }
}
