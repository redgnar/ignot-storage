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

    public function of(ParameterName $parameter): ?GivenValue
    {
        return array_find($this->values, static fn(GivenValue $value): bool => $value->parameter->value === $parameter->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->values);
    }
}
