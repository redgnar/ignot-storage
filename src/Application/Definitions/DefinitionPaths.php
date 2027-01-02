<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** @implements \IteratorAggregate<int, DefinitionPath> */
final readonly class DefinitionPaths implements \Countable, \IteratorAggregate
{
    /** @var list<DefinitionPath> */
    private array $paths;

    public function __construct(DefinitionPath ...$paths)
    {
        $this->paths = array_values($paths);
    }

    public function without(self $others): self
    {
        $values = array_map(static fn(DefinitionPath $path): string => $path->value, $others->paths);

        return new self(...array_filter($this->paths, static fn(DefinitionPath $path): bool => !\in_array($path->value, $values, true)));
    }

    public function count(): int
    {
        return \count($this->paths);
    }

    /** @return \ArrayIterator<int, DefinitionPath> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->paths);
    }
}
