<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Classification;

/** @implements \IteratorAggregate<int, ClassificationRule> */
final readonly class ClassificationRules implements \IteratorAggregate
{
    /** @var list<ClassificationRule> */
    private array $rules;

    public function __construct(ClassificationRule ...$rules)
    {
        $named = array_map(static fn(ClassificationRule $rule): string => $rule->classification->value, $rules);

        if ($named !== array_unique($named)) {
            throw new ValueNotValid('A classification has one rule.');
        }

        $this->rules = array_values($rules);
    }

    public function of(Classification $classification): ?ClassificationRule
    {
        return array_find($this->rules, static fn(ClassificationRule $rule): bool => $rule->classification->value === $classification->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
