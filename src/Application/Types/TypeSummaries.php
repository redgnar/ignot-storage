<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, TypeSummary> */
final readonly class TypeSummaries implements \Countable, \IteratorAggregate
{
    /** @var list<TypeSummary> */
    private array $types;

    public function __construct(TypeSummary ...$types)
    {
        $this->types = array_values($types);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->types, 0, $size->value));
    }

    public function last(): ?TypeSummary
    {
        return array_last($this->types);
    }

    public function count(): int
    {
        return \count($this->types);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->types);
    }
}
