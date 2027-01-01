<?php

declare(strict_types=1);

namespace App\Domain\Files;

/**
 * Each of them once, in their order.
 *
 * @implements \IteratorAggregate<int, FileId>
 */
final readonly class FileIds implements \Countable, \IteratorAggregate
{
    /** @var array<string, FileId> */
    private array $ids;

    public function __construct(FileId ...$ids)
    {
        $unique = [];

        foreach ($ids as $id) {
            $unique[$id->value] = $id;
        }

        ksort($unique, \SORT_STRING);
        $this->ids = $unique;
    }

    public function with(self ...$others): self
    {
        return new self(...array_values($this->ids), ...array_merge(...array_map(static fn(self $one): array => array_values($one->ids), array_values($others))));
    }

    public function without(self $others): self
    {
        return new self(...array_diff_key($this->ids, $others->ids));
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
