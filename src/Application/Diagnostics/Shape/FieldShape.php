<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Domain\Types\Field\FieldPath;

final readonly class FieldShape implements ConditionShape
{
    public function __construct(public FieldPath $field, public ComparisonKind $kind) {}

    public function toString(): string
    {
        return $this->field->value . ' ' . match ($this->kind) {
            ComparisonKind::Present => '!= null',
            ComparisonKind::Absent => '== null',
            default => $this->kind->value . ' ?',
        };
    }
}
