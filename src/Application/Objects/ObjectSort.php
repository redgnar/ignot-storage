<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ListField;

/** By one field and then by the id, both in the same direction. An object without a value is always last. */
final readonly class ObjectSort
{
    /** @param LocatedField|null $field null for the id alone */
    public function __construct(public ?LocatedField $field = null, public bool $descending = false)
    {
        if ($field?->part instanceof ListField) {
            throw new ValueNotValid(\sprintf('"%s" is in a list, and objects cannot be sorted by one.', $field->path()));
        }

        if ($field?->field->filterable === false) {
            throw new ValueNotValid(\sprintf('The field "%s" is not filterable, so objects cannot be sorted by it.', $field->path()));
        }
    }

    public function toString(): string
    {
        return ($this->descending ? '-' : '') . ($this->field?->path() ?? 'id');
    }
}
