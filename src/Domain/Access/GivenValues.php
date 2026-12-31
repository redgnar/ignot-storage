<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** @implements \IteratorAggregate<int, GivenValue> */
final readonly class GivenValues implements \IteratorAggregate
{
    /** @var list<GivenValue> */
    private array $values;

    public function __construct(GivenValue ...$values)
    {
        $parameters = array_map(static fn(GivenValue $value): string => $value->parameter->value, $values);

        if ($parameters !== array_unique($parameters)) {
            throw new ValueNotValid('A parameter is given one value.');
        }

        $this->values = array_values($values);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->values);
    }
}
