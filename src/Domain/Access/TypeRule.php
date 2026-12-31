<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeName;

/** What a profile sees of one type. A classification without a rule is hidden. */
final readonly class TypeRule
{
    /** @param FieldRules $fields those that differ from their classification */
    public function __construct(
        public TypeName $type,
        public ?RowFilter $filter,
        public ClassificationRules $classifications,
        public FieldRules $fields,
    ) {}

    /** Whether nothing of an object is masked or hidden. */
    public function showsAll(Fields $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->visibilityOf($field->name->value, $field) !== Visibility::Show) {
                return false;
            }

            $whole = $field instanceof ListField ? $field->of : $field;

            foreach ($whole instanceof StructureField ? $whole->fields : [] as $part) {
                if ($this->visibilityOf($field->name->value . '.' . $part->name->value, $part) !== Visibility::Show) {
                    return false;
                }
            }
        }

        return true;
    }

    private function visibilityOf(string $path, Field $field): Visibility
    {
        return $this->fields->of(new FieldPath($path))->visibility ?? $this->classifications->of($field->classification)->visibility ?? Visibility::Hide;
    }
}
