<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;

/** The field gets a computed value. */
final readonly class SetStep implements Step
{
    public function __construct(public FieldPath $field, public FormulaText $value) {}
}
