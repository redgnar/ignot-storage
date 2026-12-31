<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** @implements \IteratorAggregate<int, FieldRule> */
final readonly class FieldRules implements \IteratorAggregate
{
    /** @var list<FieldRule> */
    private array $rules;

    public function __construct(FieldRule ...$rules)
    {
        $named = array_map(static fn(FieldRule $rule): string => $rule->field->value, $rules);

        if ($named !== array_unique($named)) {
            throw new ValueNotValid('A field has one rule.');
        }

        $this->rules = array_values($rules);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
