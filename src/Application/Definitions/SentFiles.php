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

    public function of(DefinitionPath $path): ?SentFile
    {
        return array_find($this->all, static fn(SentFile $file): bool => $file->path->value === $path->value);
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
