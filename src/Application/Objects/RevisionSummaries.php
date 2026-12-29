<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, RevisionSummary> */
final readonly class RevisionSummaries implements \Countable, \IteratorAggregate
{
    /** @var list<RevisionSummary> */
    private array $summaries;

    public function __construct(RevisionSummary ...$summaries)
    {
        $this->summaries = array_values($summaries);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->summaries, 0, $size->value));
    }

    public function last(): ?RevisionSummary
    {
        return array_last($this->summaries);
    }

    public function count(): int
    {
        return \count($this->summaries);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->summaries);
    }
}
