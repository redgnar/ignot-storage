<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use Ingot\JsonPointer;

/** A field and where it is in a definition. */
final readonly class PlacedField
{
    /** @param self|null $part the structure or the list it is in */
    public function __construct(public Field $field, public FieldPath $path, public JsonPointer $at, public ?self $part = null) {}

    public function hasFields(): bool
    {
        return ($this->field instanceof ListField ? $this->field->of : $this->field) instanceof StructureField;
    }

    public function isInList(): bool
    {
        return $this->part?->field instanceof ListField;
    }

    public function list(): ?self
    {
        return $this->isInList() ? $this->part : null;
    }
}
