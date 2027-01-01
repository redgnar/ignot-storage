<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

/** With one condition when several alternatives differ only in their values. */
final readonly class AnyShape implements ConditionShape
{
    /** @var list<ConditionShape> */
    public array $conditions;

    public function __construct(ConditionShape ...$conditions)
    {
        $this->conditions = array_values($conditions);
    }

    public function toString(): string
    {
        $conditions = array_map(static fn(ConditionShape $one): string => $one->toString(), $this->conditions);

        return '(' . implode(' or ', \count($conditions) === 1 ? [...$conditions, ...$conditions] : $conditions) . ')';
    }
}
