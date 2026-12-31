<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;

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

    public function of(FieldPath $field): ?FieldRule
    {
        return array_find($this->rules, static fn(FieldRule $rule): bool => $rule->field->value === $field->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
