<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

/** @implements \IteratorAggregate<array-key, FieldName> */
final readonly class FieldNames implements \IteratorAggregate
{
    /** @var array<FieldName> */
    private array $names;

    public function __construct(FieldName ...$names)
    {
        $this->names = $names;
    }

    public function areNone(): bool
    {
        return $this->names === [];
    }

    public function has(FieldName $name): bool
    {
        return array_any($this->names, static fn(FieldName $one): bool => $one->value === $name->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->names);
    }
}
