<?php

declare(strict_types=1);

namespace App\Domain\Types;

/**
 * In one order, whoever asks, so that two who take several of them cannot wait for each other.
 *
 * @implements \IteratorAggregate<int, TypeName>
 */
final readonly class TypeNames implements \Countable, \IteratorAggregate
{
    /** @var array<string, TypeName> */
    private array $names;

    public function __construct(TypeName ...$names)
    {
        $byName = array_combine(array_map(static fn(TypeName $name): string => $name->value, $names), $names);
        ksort($byName, \SORT_STRING);
        $this->names = $byName;
    }

    public function count(): int
    {
        return \count($this->names);
    }

    /** @return \ArrayIterator<int, TypeName> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator(array_values($this->names));
    }
}
