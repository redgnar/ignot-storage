<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, PastChange> */
final readonly class PastChanges implements \IteratorAggregate
{
    /** @var list<PastChange> */
    private array $changes;

    public function __construct(PastChange ...$changes)
    {
        $this->changes = array_values($changes);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->changes);
    }
}
