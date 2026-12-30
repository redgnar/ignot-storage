<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\LocatedField;

final readonly class FieldPresence implements ObjectFilter
{
    /** @param bool $present false for objects without a value */
    public function __construct(public LocatedField $field, public bool $present) {}
}
