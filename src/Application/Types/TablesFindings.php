<?php

declare(strict_types=1);

namespace App\Application\Types;

/** @implements \IteratorAggregate<int, TablesFinding> */
final readonly class TablesFindings implements \Countable, \IteratorAggregate
{
    /** @var list<TablesFinding> */
    private array $findings;

    public function __construct(TablesFinding ...$findings)
    {
        $this->findings = array_values($findings);
    }

    public function count(): int
    {
        return \count($this->findings);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->findings);
    }
}
