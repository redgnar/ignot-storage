<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

final readonly class EveryShape implements ConditionShape
{
    /** @var list<ConditionShape> */
    public array $conditions;

    public function __construct(ConditionShape ...$conditions)
    {
        $this->conditions = array_values($conditions);
    }

    public function toString(): string
    {
        return implode(' and ', array_map(static fn(ConditionShape $one): string => $one->toString(), $this->conditions));
    }
}
