<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Migrations\ComputedValue;
use App\Domain\Migrations\FormerValues;
use App\Domain\Migrations\Formula;

final readonly class CheckedFormula implements Formula
{
    public function __construct(private Operand $operand) {}

    public function compute(FormerValues $values): ?ComputedValue
    {
        $value = $this->operand->value($values, new FormulaWork($values->cost));

        return $value === null ? null : new ComputedValue($value);
    }
}
