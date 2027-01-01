<?php

declare(strict_types=1);

namespace App\Application\Migrations;

/** @implements \IteratorAggregate<int, CopiedObject> */
final readonly class CopiedObjects implements \Countable, \IteratorAggregate
{
    /** @var list<CopiedObject> */
    private array $objects;

    public function __construct(CopiedObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function count(): int
    {
        return \count($this->objects);
    }

    /** @return \ArrayIterator<int, CopiedObject> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->objects);
    }
}
