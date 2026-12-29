<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, AuditEntry> */
final readonly class AuditEntries implements \Countable, \IteratorAggregate
{
    /** @var list<AuditEntry> */
    private array $entries;

    public function __construct(AuditEntry ...$entries)
    {
        $this->entries = array_values($entries);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->entries, 0, $size->value));
    }

    public function last(): ?AuditEntry
    {
        return array_last($this->entries);
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->entries);
    }
}
