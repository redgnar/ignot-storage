<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Types\TypeNames;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\UniqueRules;
use Ingot\JsonPointer;

/** A definition without the fields that point at some types, all of which can be added in place afterwards. */
final class DefinitionCut
{
    /** Null when a field cannot be left out. */
    public readonly ?TypeDefinition $definition;

    /** @var list<JsonPointer> the fields that cannot be left out */
    public private(set) array $needed = [];

    public function __construct(TypeDefinition $definition, private readonly TypeNames $missing)
    {
        $at = JsonPointer::fromSegments(['fields']);
        $fields = $this->cut($definition->fields, $at);

        if ($fields === [] && $this->needed === []) {
            $this->needed[] = $at;
        }

        $this->definition = $this->needed === [] ? self::with($definition, $fields) : null;
    }

    /** @return list<Field> */
    private function cut(Fields $fields, JsonPointer $at): array
    {
        $kept = [];

        foreach ($fields as $index => $field) {
            $left = $this->left($field, $at->append($index));

            if ($left !== null) {
                $kept[] = $left;
            }
        }

        return $kept;
    }

    private function left(Field $field, JsonPointer $at): ?Field
    {
        $inner = $field instanceof ListField ? $field->of : $field;

        if ($inner instanceof ReferenceField) {
            return $this->missing->has($inner->to) ? $this->without($field, $at) : $field;
        }

        if (!$inner instanceof StructureField) {
            return $field;
        }

        $before = \count($this->needed);
        $kept = $this->cut($inner->fields, $field instanceof ListField ? $at->append('of')->append('fields') : $at->append('fields'));

        if (\count($this->needed) > $before || $kept === []) {
            // What is needed inside is not when the whole can wait.
            if (!$field->required) {
                array_splice($this->needed, $before);
            }

            return \count($this->needed) > $before ? $field : $this->without($field, $at);
        }

        $structure = new StructureField($inner->name, $inner->classification, $inner->description, new Fields(...$kept), $inner->required);

        return $field instanceof ListField ? new ListField($field->name, $field->classification, $field->description, $structure, $field->required, $field->maxItems) : $structure;
    }

    private function without(Field $field, JsonPointer $at): ?Field
    {
        if (!$field->required) {
            return null;
        }

        $this->needed[] = $at;

        return $field;
    }

    /** @param list<Field> $fields */
    private static function with(TypeDefinition $definition, array $fields): TypeDefinition
    {
        $names = array_map(static fn(Field $field): string => $field->name->value, $fields);
        $has = static fn(FieldName $name): bool => \in_array($name->value, $names, true);

        return new TypeDefinition(
            $definition->name,
            $definition->description,
            new Fields(...$fields),
            $definition->versioned,
            $definition->audited,
            $definition->erasable,
            new Lookups(...array_filter(iterator_to_array($definition->lookups), static fn(Lookup $lookup): bool => array_all(iterator_to_array($lookup->fields()), $has))),
            new UniqueRules(...array_filter(iterator_to_array($definition->unique), static fn(UniqueFields $rule): bool => array_all(iterator_to_array($rule), $has))),
        );
    }
}
