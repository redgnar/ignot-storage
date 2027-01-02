<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

/** What a condition compares and how. No value it compares with is in it. */
interface ConditionShape
{
    /** The same for conditions that differ only in their values or their order. */
    public function toString(): string;
}
