<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Value\FieldValue;

/** An object without a value does not meet it, whatever the operator. */
final readonly class FieldComparison implements ObjectFilter
{
    public function __construct(public Field $field, public ComparisonOperator $operator, public FieldValue $value) {}
}
