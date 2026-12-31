<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

/** @implements \IteratorAggregate<int, Migration> */
final readonly class Migrations implements \Countable, \IteratorAggregate
{
    /** @var list<Migration> */
    private array $migrations;

    public function __construct(Migration ...$migrations)
    {
        $this->migrations = array_values($migrations);
    }

    public function count(): int
    {
        return \count($this->migrations);
    }

    /** @return \ArrayIterator<int, Migration> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->migrations);
    }
}
