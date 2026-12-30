<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** @implements \IteratorAggregate<array-key, PointingField> */
final readonly class PointingFields implements \IteratorAggregate
{
    /** @var array<PointingField> */
    private array $fields;

    public function __construct(PointingField ...$fields)
    {
        $this->fields = $fields;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }
}
