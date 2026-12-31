<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** @implements \IteratorAggregate<int, WidenedField> */
final readonly class WidenedFields implements \Countable, \IteratorAggregate
{
    /** @var list<WidenedField> */
    private array $fields;

    public function __construct(WidenedField ...$fields)
    {
        $this->fields = array_values($fields);
    }

    public function count(): int
    {
        return \count($this->fields);
    }

    /** @return \ArrayIterator<int, WidenedField> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->fields);
    }
}
