<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Domain\Types\Field\FieldPath;

final readonly class FieldShape implements ConditionShape
{
    public function __construct(public FieldPath $field, public ComparisonKind $kind) {}

    public function toString(): string
    {
        return match ($this->kind) {
            ComparisonKind::Present => $this->field->value . ' != null',
            ComparisonKind::Absent => $this->field->value . ' == null',
            ComparisonKind::ContainsNot => \sprintf('not (%s contains ?)', $this->field->value),
            default => $this->field->value . ' ' . $this->kind->value . ' ?',
        };
    }
}
