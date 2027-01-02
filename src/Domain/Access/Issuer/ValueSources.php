<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Access\ParameterName;
use App\Domain\Types\Exception\ValueNotValid;

/** @implements \IteratorAggregate<int, ValueSource> */
final readonly class ValueSources implements \IteratorAggregate
{
    /** @var list<ValueSource> */
    private array $sources;

    public function __construct(ValueSource ...$sources)
    {
        $parameters = array_map(static fn(ValueSource $source): string => $source->parameter->value, $sources);

        if ($parameters !== array_unique($parameters)) {
            throw new ValueNotValid('The value of a parameter comes from one place.');
        }

        $this->sources = array_values($sources);
    }

    public function of(ParameterName $parameter): ?ValueSource
    {
        return array_find($this->sources, static fn(ValueSource $source): bool => $source->parameter->value === $parameter->value);
    }

    /** @return \ArrayIterator<int, ValueSource> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->sources);
    }
}
