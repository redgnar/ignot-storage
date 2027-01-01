<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;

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

    public function with(self $others): self
    {
        return new self(...array_values($this->ids), ...array_values($others->ids));
    }

    /** @param TypeName $type of these objects */
    public function without(TypeName $type, ObjectKeys $keys): self
    {
        return new self(...array_filter($this->ids, static fn(ObjectId $id): bool => !$keys->has($type, $id)));
    }

    public function first(int $count): self
    {
        return new self(...\array_slice($this->ids, 0, $count));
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
