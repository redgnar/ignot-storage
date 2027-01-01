<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Migrations\Formula;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\FormulaText;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\SimpleField;

final readonly class FormulaParser implements FormulaReader
{
    public function read(FormulaText $formula, SimpleField $for, PlacedFields $former, ?PlacedField $list): Formula
    {
        return FormulaCheck::of($formula, $for, $former, $list);
    }
}
