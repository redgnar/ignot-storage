<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

/** What an entry of a list has to meet. */
final readonly class EntryShape implements ConditionShape
{
    /** @param bool $some false when no entry may meet it */
    public function __construct(public bool $some, public ConditionShape $condition) {}

    public function toString(): string
    {
        return \sprintf('%s(%s)', $this->some ? 'some' : 'none', $this->condition->toString());
    }
}
