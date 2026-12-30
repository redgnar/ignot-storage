<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Selection\SelectedFields;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\StructureValue;

/** How much of an answer the selected fields of one object take, the empty ones included. */
final class ShownSize
{
    public private(set) int $values = 0;

    public private(set) int $bytes = 0;

    public function __construct(ShownObject $object)
    {
        $this->addFields($object->view->content->values, $object->selection->fields, false);
    }

    private function addFields(FieldValues $content, SelectedFields $shown, bool $inEntry): void
    {
        foreach ($shown as $selected) {
            $field = $selected->field;
            $value = $content->of($field->name);

            // An entry of a list does not show its empty fields.
            if ($value === null && $inEntry) {
                continue;
            }

            ++$this->values;
            $this->bytes += \strlen($field->name->value) + 4;

            if ($value instanceof StructureValue && $field instanceof StructureField) {
                $this->addFields($value->values, $selected->inside ?? SelectedFields::all($field->fields), false);
            } elseif ($value instanceof ListValue) {
                foreach ($value->entries as $entry) {
                    ++$this->values;
                    $entry instanceof StructureValue && $selected->inside !== null ? $this->addFields($entry->values, $selected->inside, true) : $this->addValue($entry);
                }
            } else {
                $this->addValue($value);
            }
        }
    }

    private function addValue(?FieldValue $value): void
    {
        if ($value instanceof StructureValue) {
            $this->values += \count((array) $value->toJson());
        }

        $this->bytes += \strlen(json_encode($value?->toJson(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }
}
