<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Types\TypeNames;
use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, WantedType> */
final readonly class WantedTypes implements \IteratorAggregate
{
    /** @var list<WantedType> */
    private array $types;

    public function __construct(WantedType ...$types)
    {
        $this->types = array_values($types);
    }

    /** @param callable(WantedType): bool $which */
    public function names(callable $which): TypeNames
    {
        return new TypeNames(...array_map(static fn(WantedType $one): TypeName => $one->definition->name, array_values(array_filter($this->types, $which))));
    }

    /** @return \ArrayIterator<int, WantedType> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->types);
    }
}
