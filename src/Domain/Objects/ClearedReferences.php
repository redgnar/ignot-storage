<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\ReferenceValue;
use App\Domain\Types\Value\StructureValue;

/** Takes the references to some objects out of the content of another. What is left without any value goes with them. */
final readonly class ClearedReferences
{
    private function __construct(private ObjectKeys $gone) {}

    public static function in(Fields $fields, ObjectContent $content, ObjectKeys $gone): ObjectContent
    {
        return new ObjectContent($fields, ...new self($gone)->fields($fields, $content->values));
    }

    /** @return list<NamedValue> */
    private function fields(Fields $fields, FieldValues $values): array
    {
        $left = [];

        foreach ($fields as $field) {
            $value = $values->of($field->name);
            $value = $value === null ? null : $this->value($field, $value);

            if ($value !== null) {
                $left[] = new NamedValue($field->name, $value);
            }
        }

        return $left;
    }

    private function value(Field $field, FieldValue $value): ?FieldValue
    {
        if ($field instanceof ReferenceField && $value instanceof ReferenceValue && $this->gone->has($field->to, $value->id)) {
            return null;
        }

        if ($field instanceof StructureField && $value instanceof StructureValue) {
            $left = $this->fields($field->fields, $value->values);

            return $left === [] ? null : new StructureValue(new FieldValues($field->fields, ...$left));
        }

        if ($field instanceof ListField && $value instanceof ListValue) {
            $entries = [];

            foreach ($value->entries as $entry) {
                $entry = $this->value($field->of, $entry);

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }

            return $entries === [] ? null : new ListValue($field->maxItems, ...$entries);
        }

        return $value;
    }
}
