<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, ObjectView> */
final readonly class ObjectViews implements \Countable, \IteratorAggregate
{
    /** @var list<ObjectView> */
    private array $views;

    public function __construct(ObjectView ...$views)
    {
        $this->views = array_values($views);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->views, 0, $size->value));
    }

    public function last(): ?ObjectView
    {
        return array_last($this->views);
    }

    public function count(): int
    {
        return \count($this->views);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->views);
    }
}
