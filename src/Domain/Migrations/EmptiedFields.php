<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;

/**
 * How many objects pass with a field left empty that had a value.
 *
 * @implements \IteratorAggregate<string, int>
 */
final readonly class EmptiedFields implements \IteratorAggregate
{
    /** @param array<string, int> $objects by the paths of the fields */
    private function __construct(private array $objects) {}

    public static function none(): self
    {
        return new self([]);
    }

    public function plus(FieldPath $field, int $objects = 1): self
    {
        return new self([$field->value => ($this->objects[$field->value] ?? 0) + $objects] + $this->objects);
    }

    /** @return \ArrayIterator<string, int> by the paths of the fields */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->objects);
    }
}
