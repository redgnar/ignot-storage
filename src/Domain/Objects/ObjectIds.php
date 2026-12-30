<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/**
 * Each of them once, in their order.
 *
 * @implements \IteratorAggregate<int, ObjectId>
 */
final readonly class ObjectIds implements \Countable, \IteratorAggregate
{
    /** @var array<string, ObjectId> */
    private array $ids;

    public function __construct(ObjectId ...$ids)
    {
        $unique = [];

        foreach ($ids as $id) {
            $unique[$id->value] = $id;
        }

        ksort($unique, \SORT_STRING);
        $this->ids = $unique;
    }

    public function has(ObjectId $id): bool
    {
        return isset($this->ids[$id->value]);
    }

    public function count(): int
    {
        return \count($this->ids);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator(array_values($this->ids));
    }
}
