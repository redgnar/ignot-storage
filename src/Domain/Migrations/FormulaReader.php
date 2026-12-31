<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Migrations\Exception\FormulaNotValid;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\SimpleField;

interface FormulaReader
{
    /**
     * @param SimpleField $for the field that gets the value
     * @param PlacedFields $former what the formula can use
     * @param PlacedField|null $list the former list whose entries it is computed for
     *
     * @throws FormulaNotValid with everything that is wrong
     */
    public function read(FormulaText $formula, SimpleField $for, PlacedFields $former, ?PlacedField $list): Formula;
}
