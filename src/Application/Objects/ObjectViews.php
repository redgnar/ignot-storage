<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<int, ObjectView> */
final readonly class ObjectViews implements \Countable, \IteratorAggregate
{
    /** @var list<ObjectView> */
    private array $views;

    /** @param bool $more whether others follow */
    public function __construct(public bool $more, ObjectView ...$views)
    {
        $this->views = array_values($views);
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
