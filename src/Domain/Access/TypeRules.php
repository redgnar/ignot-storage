<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;

/** @implements \IteratorAggregate<int, TypeRule> of the types that are named */
final readonly class TypeRules implements \IteratorAggregate
{
    /** In the place of a name, for every type that has no rule of its own. */
    public const string EVERY_TYPE = '*';

    /** @var list<TypeRule> */
    private array $rules;

    /** @param ClassificationRules|null $others what is seen of the types without a rule of their own, null when they do not exist for the profile */
    public function __construct(public ?ClassificationRules $others, TypeRule ...$rules)
    {
        $types = array_map(static fn(TypeRule $rule): string => $rule->type->value, $rules);

        if (($types === [] && $others === null) || $types !== array_unique($types)) {
            throw new ValueNotValid('A profile has rules for at least one type, and one for each.');
        }

        $this->rules = array_values($rules);
    }

    /** @return TypeRule|null null when the type does not exist for the profile */
    public function of(TypeName $type): ?TypeRule
    {
        return $this->named($type) ?? ($this->others === null ? null : new TypeRule($type, null, $this->others, new FieldRules(), new MajorVersion(1)));
    }

    /** @return TypeRule|null null when it has no rule of its own */
    public function named(TypeName $type): ?TypeRule
    {
        return array_find($this->rules, static fn(TypeRule $rule): bool => $rule->type->value === $type->value);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
