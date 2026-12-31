<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, TypeRule> */
final readonly class TypeRules implements \IteratorAggregate
{
    /** @var list<TypeRule> */
    private array $rules;

    public function __construct(TypeRule ...$rules)
    {
        $types = array_map(static fn(TypeRule $rule): string => $rule->type->value, $rules);

        if ($types === [] || $types !== array_unique($types)) {
            throw new ValueNotValid('A profile has rules for at least one type, and one for each.');
        }

        $this->rules = array_values($rules);
    }

    /** @return TypeRule|null null when the type does not exist for the profile */
    public function of(TypeName $type): ?TypeRule
    {
        return array_find($this->rules, static fn(TypeRule $rule): bool => $rule->type->value === $type->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
