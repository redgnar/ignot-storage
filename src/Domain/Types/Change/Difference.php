<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** One thing two definitions of a type do not agree on. */
final readonly class Difference
{
    /**
     * @param JsonPointer $at in the new definition; what is gone is missing at its "fields"
     * @param FieldPath|null $field as it is called in the definition that has it, null when it is about the type itself
     */
    public function __construct(public DifferenceKind $kind, public JsonPointer $at, public ?FieldPath $field = null) {}

    public function finding(): MappingError
    {
        $about = $this->field === null ? '' : \sprintf('The field "%s": ', $this->field->value);

        return new MappingError($this->at, 'definition.needs_migration', $about . match ($this->kind) {
            DifferenceKind::RequiredField => 'it is new, and the objects that are there have no value for it, so it cannot be required.',
            DifferenceKind::Removal => 'it is not there any more, and its values would be lost.',
            DifferenceKind::Kind => 'its values are of another kind.',
            DifferenceKind::Required => 'objects that are there may be without a value.',
            DifferenceKind::NarrowerLimit => 'values that are there may be outside the new limit.',
            DifferenceKind::Digits => 'its values are stored with another precision and scale.',
            DifferenceKind::Target => 'its values point at objects of another type.',
            DifferenceKind::OnDelete => 'what a deletion does cannot change in place.',
            DifferenceKind::Option => 'This cannot be switched in place.',
            default => throw new \LogicException(\sprintf('A difference of the kind "%s" needs no migration.', $this->kind->name)),
        });
    }
}
