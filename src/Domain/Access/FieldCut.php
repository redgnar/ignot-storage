<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;

/** Leaves of fields what may be seen of them. */
final readonly class FieldCut
{
    /** @param \Closure(string, Field, Field): ?Field $seen what is left of a field, from its path, the whole field, and the field with what is seen inside. Null when nothing is */
    public function __construct(private \Closure $seen) {}

    /** @return Fields|null null when nothing is left */
    public function of(Fields $fields): ?Fields
    {
        return $this->inside($fields, '');
    }

    /** @param string $within the beginning of the paths of these fields */
    private function inside(Fields $fields, string $within): ?Fields
    {
        $left = [];

        foreach ($fields as $field) {
            $part = $this->part($field);
            $part = $part === null ? null : ($this->seen)($within . $field->name->value, $field, $part);

            if ($part !== null) {
                $left[] = $part;
            }
        }

        return $left === [] ? null : new Fields(...$left);
    }

    /** @return Field|null null when nothing inside is seen */
    private function part(Field $field): ?Field
    {
        $within = $field->name->value . '.';

        if ($field instanceof StructureField) {
            $inside = $this->inside($field->fields, $within);

            return $inside === null ? null : $field->showing($inside);
        }

        if ($field instanceof ListField && $field->of instanceof StructureField) {
            $inside = $this->inside($field->of->fields, $within);

            return $inside === null ? null : $field->showing($inside);
        }

        return $field;
    }
}
