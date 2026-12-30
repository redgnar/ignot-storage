<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\StructureValue;

/** A simple field and where it is: in the object itself or in one of its structures. */
final readonly class LocatedField
{
    /** @param StructureField|null $structure null for a field of the object itself */
    public function __construct(public SimpleField $field, public ?StructureField $structure = null) {}

    /**
     * @param string $path such as "total" or "address.city"
     *
     * @return self|StructureField|ListField|null a structure when the path names a whole one, a list for whatever is in it, null when it names nothing
     */
    public static function find(Fields $fields, string $path): self|StructureField|ListField|null
    {
        $names = explode('.', $path, 2);
        $field = self::named($fields, $names[0]);

        if (!isset($names[1]) || $field instanceof ListField) {
            return $field instanceof SimpleField ? new self($field) : $field;
        }

        $inner = $field instanceof StructureField ? self::named($field->fields, $names[1]) : null;

        return $inner instanceof SimpleField ? new self($inner, $field) : null;
    }

    public function path(): string
    {
        return ($this->structure === null ? '' : $this->structure->name->value . '.') . $this->field->name->value;
    }

    /** Whether every object has a value. */
    public function isRequired(): bool
    {
        return $this->field->required && $this->structure?->required !== false;
    }

    public function valueIn(ObjectContent $content): ?SimpleValue
    {
        $structure = $this->structure === null ? null : $content->valueOf($this->structure->name);
        $value = $this->structure === null
            ? $content->valueOf($this->field->name)
            : ($structure instanceof StructureValue ? $structure->values->of($this->field->name) : null);

        return $value instanceof SimpleValue ? $value : null;
    }

    /** Why it cannot be compared or sorted by as a whole. */
    public static function refusalOf(StructureField|ListField $field): string
    {
        if ($field instanceof ListField) {
            return \sprintf('"%s" is a list, and objects cannot be filtered or sorted by one.', $field->name->value);
        }

        $names = array_map(static fn(Field $inner): string => $field->name->value . '.' . $inner->name->value, iterator_to_array($field->fields));

        return \sprintf('"%s" is a structure. Name one of its fields, such as "%s".', $field->name->value, $names[0]);
    }

    private static function named(Fields $fields, string $name): SimpleField|StructureField|ListField|null
    {
        $field = array_find(iterator_to_array($fields), static fn(Field $field): bool => $field->name->value === $name);

        return $field instanceof SimpleField || $field instanceof StructureField || $field instanceof ListField ? $field : null;
    }
}
