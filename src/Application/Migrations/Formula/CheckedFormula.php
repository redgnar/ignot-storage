<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Migrations\ComputedValue;
use App\Domain\Migrations\FormerValues;
use App\Domain\Migrations\Formula;
use App\Domain\Types\Change\PlacedField;

final readonly class CheckedFormula implements Formula
{
    /** @var list<PlacedField> */
    private array $sources;

    public function __construct(private Operand $operand, PlacedField ...$sources)
    {
        $this->sources = array_values($sources);
    }

    public function compute(FormerValues $values): ?ComputedValue
    {
        $value = $this->operand->value($values, new FormulaWork($values->cost));

        return $value === null ? null : new ComputedValue($value);
    }

    public function hasSource(FormerValues $values): bool
    {
        return array_any($this->sources, static fn(PlacedField $source): bool => $values->of($source) !== null);
    }
}
