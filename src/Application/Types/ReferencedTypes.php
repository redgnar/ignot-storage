<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\Exception\DefinitionNotValid;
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
    public function __construct(private TypeRepository $types) {}

    /** @throws DefinitionNotValid when a field points at a type that is not there */
    public function check(TypeDefinition $definition): void
    {
        $findings = [];

        foreach (self::references($definition->fields, '/fields') as $at => $field) {
            // A type can point at itself.
            if ($field->to->value === $definition->name->value) {
                continue;
            }

            $target = $this->types->find($field->to);

            if ($target?->isActive() !== true) {
                $findings[] = new MappingError(JsonPointer::fromString($at . '/to'), 'definition.unknown_type', \sprintf('There is no type "%s". It has to be defined first.', $field->to->value), $field->to->value);
            } elseif ($field->onDelete === OnDelete::Cascade && $target->definition->erasable && !$definition->erasable) {
                $findings[] = new MappingError(JsonPointer::fromString($at . '/on_delete'), 'definition.not_erasable', \sprintf('Objects of the type "%s" can be erased, and these with them. This type has to be "erasable" too.', $field->to->value), 'cascade');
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
