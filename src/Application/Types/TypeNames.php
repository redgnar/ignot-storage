<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, TypeName> */
final readonly class TypeNames implements \IteratorAggregate
{
    /** @var list<TypeName> */
    private array $names;

    public function __construct(TypeName ...$names)
    {
        $this->names = array_values($names);
    }

    public function has(TypeName $name): bool
    {
        return array_any($this->names, static fn(TypeName $one): bool => $one->value === $name->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->names);
    }
}
