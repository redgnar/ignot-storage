<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use Ingot\JsonPointer;

/**
 * Every field of a definition, each structure and list before what is in it.
 *
 * @implements \IteratorAggregate<string, PlacedField>
 */
final readonly class PlacedFields implements \IteratorAggregate
{
    /** @var array<string, PlacedField> by their paths */
    private array $fields;

    public function __construct(PlacedField ...$fields)
    {
        $byPath = [];

        foreach ($fields as $field) {
            $byPath[$field->path->value] = $field;
        }

        $this->fields = $byPath;
    }

    public static function of(Fields $fields): self
    {
        return new self(...self::found($fields, JsonPointer::root()->append('fields'), null));
    }

    public function at(FieldPath $path): ?PlacedField
    {
        return $this->fields[$path->value] ?? null;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }

    /** @return list<PlacedField> */
    private static function found(Fields $fields, JsonPointer $within, ?PlacedField $part): array
    {
        $found = [];

        foreach ($fields as $index => $field) {
            $at = $within->append($index);
            $found[] = $placed = new PlacedField($field, new FieldPath(($part === null ? '' : $part->path->value . '.') . $field->name->value), $at, $part);
            $structure = $field instanceof ListField ? $field->of : $field;

            if ($structure instanceof StructureField) {
                array_push($found, ...self::found($structure->fields, ($field instanceof ListField ? $at->append('of') : $at)->append('fields'), $placed));
            }
        }

        return $found;
    }
}
