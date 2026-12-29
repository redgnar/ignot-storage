<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;

/** By one field and then by the id, both in the same direction. An object without a value is always last. */
final readonly class ObjectSort
{
    /** @param Field|null $field null for the id alone */
    public function __construct(public ?Field $field = null, public bool $descending = false)
    {
        if ($field?->filterable === false) {
            throw new ValueNotValid(\sprintf('The field "%s" is not filterable, so objects cannot be sorted by it.', $field->name->value));
        }
    }

    public function toString(): string
    {
        return ($this->descending ? '-' : '') . ($this->field->name->value ?? 'id');
    }
}
