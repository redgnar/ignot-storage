<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\StructureValue;

/** The values of an object as it was, seen from one entry of a list or from outside of them. */
final readonly class FormerValues
{
    public function __construct(private ObjectContent $content, public ComputingCost $cost = new ComputingCost(), private ?FieldValue $entry = null) {}

    /** @param PlacedField $field one of the object, of a structure, or of the list the entry is from */
    public function of(PlacedField $field): ?FieldValue
    {
        if ($field->part === null) {
            return $this->content->valueOf($field->field->name);
        }

        $structure = $field->isInList() ? $this->entry : $this->content->valueOf($field->part->field->name);

        return $structure instanceof StructureValue ? $structure->values->of($field->field->name) : null;
    }

    public function entry(FieldValue $entry): self
    {
        return new self($this->content, $this->cost, $entry);
    }
}
