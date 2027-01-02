<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

final readonly class IdShape implements ConditionShape
{
    /** @param bool $among false when the ids are those that are left out */
    public function __construct(public bool $among) {}

    public function toString(): string
    {
        return $this->among ? 'id in ?' : 'id not in ?';
    }
}
