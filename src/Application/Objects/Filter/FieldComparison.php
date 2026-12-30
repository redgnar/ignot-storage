<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\LocatedField;
use App\Domain\Types\Value\SimpleValue;

/** An object without a value does not meet it, whatever the operator. */
final readonly class FieldComparison implements ObjectFilter
{
    public function __construct(public LocatedField $field, public ComparisonOperator $operator, public SimpleValue $value) {}
}
