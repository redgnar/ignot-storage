<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Objects\Port\PointingFieldReader;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

final readonly class ReferencedTypes
{
    public function __construct(private TypeRepository $types, private PointingFieldReader $pointingFields) {}

    /** @throws DefinitionNotValid when a field points at a type that is not there */
    public function check(TypeDefinition $definition): void
    {
        $findings = [];

        foreach (self::references($definition->fields, '/fields') as $at => $field) {
            // A type can point at itself.
            $itself = $field->to->value === $definition->name->value;
            $target = $itself ? null : $this->types->find($field->to);

            if (!$itself && $target?->isActive() !== true) {
                $findings[] = new MappingError(JsonPointer::fromString($at . '/to'), 'definition.unknown_type', \sprintf('There is no type "%s". It has to be defined first.', $field->to->value), $field->to->value);

                continue;
            }

            if ($field->onDelete !== OnDelete::Cascade) {
                continue;
            }

            $owner = $target->definition ?? $definition;

            if ($owner->erasable && !$definition->erasable) {
                $findings[] = new MappingError(JsonPointer::fromString($at . '/on_delete'), 'definition.not_erasable', \sprintf('Objects of the type "%s" can be erased, and these with them. This type has to be "erasable" too.', $field->to->value), 'cascade');
            }

            if ($definition->name->value === 'id' || array_any(iterator_to_array($owner->fields), static fn(Field $one): bool => $one->name->value === $definition->name->value)) {
                $findings[] = new MappingError(JsonPointer::fromString('/name'), 'definition.name_taken', \sprintf('An object of the type "%s" shows what depends on it by the name of the type, and it already has a "%s".', $field->to->value, $definition->name->value), $definition->name->value);
            }
        }

        if ($findings !== []) {
            throw new DefinitionNotValid(ErrorReport::of(...$findings));
        }
    }

    /** @throws DefinitionNotValid when the types whose objects depend on those of this one do not go with it */
    public function checkDependents(TypeDefinition $definition): void
    {
        $dependents = $findings = [];

        foreach ($this->pointingFields->fields($definition->name) as $field) {
            if ($field->onDelete !== OnDelete::Cascade) {
                continue;
            }

            $dependent = $field->type->definition;
            $dependents[$dependent->name->value] = true;

            if ($definition->erasable && !$dependent->erasable && $dependent->name->value !== $definition->name->value) {
                $findings[] = new MappingError(JsonPointer::fromString('/erasable'), 'definition.not_erasable', \sprintf('Objects of the type "%s" depend on those of this one, and would have to be erased with them. That type has to be "erasable" first.', $dependent->name->value), true);
            }
        }

        foreach ($definition->fields as $index => $field) {
            if (isset($dependents[$field->name->value])) {
                $findings[] = new MappingError(JsonPointer::fromSegments(['fields', $index, 'name']), 'definition.name_taken', \sprintf('Objects of the type "%s" depend on those of this type, which show them by that name.', $field->name->value), $field->name->value);
            }
        }

        if ($findings !== []) {
            throw new DefinitionNotValid(ErrorReport::of(...$findings));
        }
    }

    /** @return \Generator<string, ReferenceField> by where they are in the definition */
    private static function references(Fields $fields, string $within): \Generator
    {
        foreach ($fields as $index => $field) {
            $at = $within . '/' . $index;

            if ($field instanceof ListField) {
                $field = $field->of;
                $at .= '/of';
            }

            if ($field instanceof ReferenceField) {
                yield $at => $field;
            } elseif ($field instanceof StructureField) {
                yield from self::references($field->fields, $at . '/fields');
            }
        }
    }
}
