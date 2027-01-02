<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;

/**
 * What a profile sees of what a former version of a type wrote: no more of a field than its rule allowed then, and no
 * more than the rule of the field it has become allows now.
 */
final readonly class PastRule
{
    private PlacedFields $placed;

    private bool $showsEverything;

    /** @param Fields $present every field the type has now */
    public function __construct(private TypeRule $rule, private Fields $present)
    {
        $this->placed = PlacedFields::of($present);
        $this->showsEverything = $rule->showsAllOf($present);
    }

    /**
     * Of a version since which every field stayed where it was: the present fields, so that one that was added has no value.
     *
     * @return Fields|null null when nothing is seen
     */
    public function since(Fields $then): ?Fields
    {
        $then = PlacedFields::of($then);

        return new FieldCut(function (string $path, Field $field, Field $part) use ($then): ?Field {
            $now = $this->rule->visibilityOf($path, $field);
            $former = $then->at(new FieldPath($path));

            return match ($former === null ? $now : $now->orStricter($this->rule->visibilityOf($path, $former->field))) {
                Visibility::Write, Visibility::Show => $part,
                Visibility::Mask => new MaskedField($part),
                Visibility::Hide => null,
            };
        })->of($this->present);
    }

    /**
     * Of a version before a migration: its own fields.
     *
     * @param Fields $then the fields of the former version
     * @param FieldSuccession $became what they have become until now
     *
     * @return Fields|null null when nothing is seen
     */
    public function before(Fields $then, FieldSuccession $became): ?Fields
    {
        return new FieldCut(function (string $path, Field $field, Field $part) use ($became): ?Field {
            $place = $became->of(new FieldPath($path));
            $present = $place === null ? null : $this->placed->at($place);

            // Nobody can say any more what is to be seen of it.
            if ($present === null) {
                return $this->showsEverything ? self::left($part, Visibility::Show, $this->rule->visibilityOf($path, $field), $field) : null;
            }

            $path = new FieldPath($path);
            $whole = $present->part === null ? Visibility::Show : $this->rule->visibilityAt($present->part);
            // What a rule says of a field by its name, it says of the field under its former name too.
            $before = $this->rule->fields->of($present->path)->visibility ?? $this->rule->classifications->of($field->classification)->visibility ?? Visibility::Hide;

            return self::left($part, $this->rule->visibilityAt($present), $before->orStricter($this->rule->fields->of($path)->visibility ?? $before), $whole->showsAll() ? $present->field : null);
        })->of($then);
    }

    /**
     * @param Field|null $present the field whose mask is allowed now, null when the mask is that of the structure it is in
     */
    private static function left(Field $part, Visibility $now, Visibility $then, ?Field $present): ?Field
    {
        $seen = $now->orStricter($then);

        return match (true) {
            $seen === Visibility::Hide => null,
            $seen->showsAll() => $part,
            // Two kinds of field show other parts of the same value, and together they would show both.
            $now === Visibility::Mask && ($present === null || new MaskedField($present)->shows() !== new MaskedField($part)->shows()) => new MaskedField($part, MaskedPart::Nothing),
            default => new MaskedField($part),
        };
    }
}
