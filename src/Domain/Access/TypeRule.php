<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\SimpleField;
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

    /**
     * What is seen of the fields of the type: the hidden ones are not there, and a MaskedField stands for a masked one.
     *
     * @return Fields|null null when nothing is
     */
    public function shown(Fields $fields): ?Fields
    {
        return $this->only($fields, '');
    }

    /** @param string $within the beginning of the paths of these fields */
    private function only(Fields $fields, string $within): ?Fields
    {
        $shown = [];

        foreach ($fields as $field) {
            $visibility = $this->visibilityOf($within . $field->name->value, $field);
            $part = $visibility === Visibility::Hide ? null : $this->part($field);

            if ($part !== null) {
                $shown[] = $visibility === Visibility::Mask ? new MaskedField($part) : $part;
            }
        }

        return $shown === [] ? null : new Fields(...$shown);
    }

    /** @return SimpleField|StructureField|ListField|null null when nothing inside is seen */
    private function part(Field $field): SimpleField|StructureField|ListField|null
    {
        $structure = $field instanceof ListField ? $field->of : $field;

        if (($field instanceof StructureField || $field instanceof ListField) && $structure instanceof StructureField) {
            $inside = $this->only($structure->fields, $field->name->value . '.');

            return $inside === null ? null : $field->showing($inside);
        }

        return $field instanceof SimpleField || $field instanceof ListField ? $field : throw new \LogicException(\sprintf('No rule for a field of class %s.', $field::class));
    }

    private function visibilityOf(string $path, Field $field): Visibility
    {
        return $this->fields->of(new FieldPath($path))->visibility ?? $this->classifications->of($field->classification)->visibility ?? Visibility::Hide;
    }
}
