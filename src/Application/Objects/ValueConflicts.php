<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, ValueConflict> */
final readonly class ValueConflicts implements \Countable, \IteratorAggregate
{
    /** @var list<ValueConflict> */
    private array $conflicts;

    public function __construct(ValueConflict ...$conflicts)
    {
        $this->conflicts = array_values($conflicts);
    }

    public function of(TypeName $type, ObjectId $id): self
    {
        return new self(...array_filter($this->conflicts, static fn(ValueConflict $one): bool => $one->key->type->value === $type->value && $one->key->id->value === $id->value));
    }

    public function count(): int
    {
        return \count($this->conflicts);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->conflicts);
    }
}
