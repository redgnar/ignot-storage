<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/**
 * Those of one type, in the order of their numbers.
 *
 * @implements \IteratorAggregate<int, SentMigration>
 */
final readonly class SentMigrations implements \Countable, \IteratorAggregate
{
    /** @var list<SentMigration> */
    private array $all;

    public function __construct(SentMigration ...$all)
    {
        usort($all, static fn(SentMigration $one, SentMigration $other): int => $one->number <=> $other->number);
        $this->all = $all;
    }

    public function and(SentMigration $one): self
    {
        return new self(...$this->all, ...[$one]);
    }

    public function at(int $number): ?SentMigration
    {
        return array_find($this->all, static fn(SentMigration $one): bool => $one->number === $number);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, SentMigration> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
