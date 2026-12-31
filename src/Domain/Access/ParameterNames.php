<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** @implements \IteratorAggregate<int, ParameterName> */
final readonly class ParameterNames implements \IteratorAggregate
{
    /** @var list<ParameterName> */
    private array $names;

    public function __construct(ParameterName ...$names)
    {
        $values = array_map(static fn(ParameterName $name): string => $name->value, $names);

        if ($values !== array_unique($values)) {
            throw new ValueNotValid('Two parameters have the same name.');
        }

        $this->names = array_values($names);
    }

    public function has(ParameterName $name): bool
    {
        return array_any($this->names, static fn(ParameterName $one): bool => $one->value === $name->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->names);
    }
}
