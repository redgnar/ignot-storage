<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, TakenValue> */
final readonly class TakenValues implements \Countable, \IteratorAggregate
{
    /** @var list<TakenValue> */
    private array $values;

    public function __construct(TakenValue ...$values)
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
