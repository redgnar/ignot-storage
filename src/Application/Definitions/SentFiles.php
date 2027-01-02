<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** @implements \IteratorAggregate<int, SentFile> */
final readonly class SentFiles implements \Countable, \IteratorAggregate
{
    /** @var list<SentFile> */
    private array $all;

    public function __construct(SentFile ...$all)
    {
        $this->all = array_values($all);
    }

    public function count(): int
    {
        return \count($this->all);
    }

    /** @return \ArrayIterator<int, SentFile> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
