<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;

/** What a profile sees of one type. A classification without a rule is hidden. */
final readonly class TypeRule
{
    /**
     * @param FieldRules $fields those that differ from their classification
     * @param MajorVersion $checked the version of the type whose fields it names
     */
    public function __construct(
        public TypeName $type,
        public ?RowFilter $filter,
        public ClassificationRules $classifications,
        public FieldRules $fields,
        public MajorVersion $checked,
    ) {}

    /**
     * What is seen of the fields of the type: the hidden ones are not there, and a MaskedField stands for a masked one.
     *
     * @return Fields|null null when nothing is
     */
    public function shown(Fields $fields): ?Fields
    {
        return new FieldCut(fn(string $path, Field $field, Field $part): ?Field => match ($this->visibilityOf($path, $field)) {
            Visibility::Show => $part,
            Visibility::Mask => new MaskedField($part),
            Visibility::Hide => null,
        })->of($fields);
    }

    /** Whether nothing of these fields is hidden or masked. */
    public function showsAllOf(Fields $fields): bool
    {
        return array_all(iterator_to_array(PlacedFields::of($fields)), fn(PlacedField $placed): bool => $this->visibilityOf($placed->path->value, $placed->field) === Visibility::Show);
    }

    /** Of a field where it is: of one in a structure or a list nobody sees more than of the whole. */
    public function visibilityAt(PlacedField $placed): Visibility
    {
        $own = $this->visibilityOf($placed->path->value, $placed->field);

        return $placed->part === null ? $own : $own->orStricter($this->visibilityAt($placed->part));
    }

    /**
     * What is seen after a change that was not seen before. Nothing was seen of a field that is new.
     *
     * @param Fields|null $former null of a type that is new
     * @param FieldSuccession $became what the former fields have become
     */
    public function widenedBy(?Fields $former, FieldSuccession $became, Fields $new): WidenedFields
    {
        $before = $widened = [];

        foreach ($former === null ? [] : PlacedFields::of($former) as $placed) {
            $before[$became->of($placed->path)->value ?? ''] = $this->seenOf($placed);
        }

        foreach (PlacedFields::of($new) as $path => $placed) {
            $then = $before[$path] ?? new SeenPart(Visibility::Hide);
            $now = $this->seenOf($placed);

            if ($now->showsMoreThan($then)) {
                $widened[] = new WidenedField($placed->path, $then, $now);
            }
        }

        return new WidenedFields(...$widened);
    }

    private function seenOf(PlacedField $placed): SeenPart
    {
        $visibility = $this->visibilityAt($placed);
        // Nothing is left of what is in a masked structure.
        $isMaskedAlone = $visibility === Visibility::Mask && ($placed->part === null || $this->visibilityAt($placed->part) === Visibility::Show);

        return new SeenPart($visibility, $isMaskedAlone ? new MaskedField($placed->field)->shows() : MaskedPart::Nothing);
    }

    /** Of the field itself. Of one in a structure or a list nobody sees more than of the whole. */
    public function visibilityOf(string $path, Field $field): Visibility
    {
        return $this->fields->of(new FieldPath($path))->visibility ?? $this->classifications->of($field->classification)->visibility ?? Visibility::Hide;
    }
}
