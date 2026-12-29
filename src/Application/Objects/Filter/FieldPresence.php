<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Domain\Types\Field\Field;

final readonly class FieldPresence implements ObjectFilter
{
    /** @param bool $present false for objects without a value */
    public function __construct(public Field $field, public bool $present) {}
}
