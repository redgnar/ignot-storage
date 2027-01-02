<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Types\TypeNames;
use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, TypeRoute> */
final readonly class TypeRoutes implements \IteratorAggregate
{
    /** @var list<TypeRoute> */
    private array $all;

    public function __construct(TypeRoute ...$all)
    {
        $this->all = array_values($all);
    }

    /** @param callable(TypeRoute): bool $which */
    public function names(callable $which): TypeNames
    {
        return new TypeNames(...array_map(static fn(TypeRoute $one): TypeName => $one->name(), array_values(array_filter($this->all, $which))));
    }

    /** @return \ArrayIterator<int, TypeRoute> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
