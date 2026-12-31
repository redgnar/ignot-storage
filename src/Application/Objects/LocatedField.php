<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\Error\MappingFailed;
use Ingot\Source;
use Ingot\Tree\JsonNode;

/** A simple field and where it is: in the object itself, in one of its structures or in the entries of a list. */
final readonly class LocatedField
{
    /** @param StructureField|ListField|null $part null for a field of the object itself */
    public function __construct(public SimpleField $field, public StructureField|ListField|null $part = null) {}

    /**
     * @param string $path such as "total", "address.city", "items.quantity", or "tags" for a list of simple values
     *
     * @return self|StructureField|ListField|null a structure or a list of structures when the path names a whole one, null when it names nothing
     */
    public static function find(Fields $fields, string $path): self|StructureField|ListField|null
    {
        $names = explode('.', $path, 2);
        $field = self::named($fields, $names[0]);

        if (!isset($names[1])) {
            return match (true) {
                $field instanceof SimpleField => new self($field),
                $field instanceof ListField && $field->of instanceof SimpleField => new self($field->of, $field),
                default => $field,
            };
        }

        $structure = $field instanceof ListField ? $field->of : $field;
        $inner = $structure instanceof StructureField ? self::named($structure->fields, $names[1]) : null;

        return $inner instanceof SimpleField && !$field instanceof SimpleField ? new self($inner, $field) : null;
    }

    /** @return \Generator<self> every simple field, wherever it is */
    public static function all(Fields $fields): \Generator
    {
        foreach ($fields as $field) {
            if ($field instanceof SimpleField) {
                yield new self($field);
            } elseif ($field instanceof StructureField || $field instanceof ListField) {
                foreach ($field instanceof ListField ? $field->fields() : $field->fields as $inner) {
                    if ($inner instanceof SimpleField) {
                        yield new self($inner, $field);
                    }
                }
            }
        }
    }

    public function path(): string
    {
        if ($this->part instanceof ListField && $this->part->of === $this->field) {
            return $this->part->name->value;
        }

        return ($this->part === null ? '' : $this->part->name->value . '.') . $this->field->name->value;
    }

    /** Whether every object has a value. */
    public function isRequired(): bool
    {
        return $this->field->required && $this->part?->required !== false;
    }

    /**
     * @param mixed $json as it would be in a document
     *
     * @throws ValueNotValid when the field cannot have it
     */
    public function read(mixed $json): SimpleValue
    {
        try {
            return $this->field->read(JsonNode::of(Source::array([$json]))->get('/0'));
        } catch (MappingFailed $refusal) {
            throw new ValueNotValid($refusal->report()->errors[0]->message, previous: $refusal);
        }
    }

    public function valueIn(ObjectContent $content): ?SimpleValue
    {
        $structure = $this->part === null ? null : $content->valueOf($this->part->name);
        $value = $this->part === null
            ? $content->valueOf($this->field->name)
            : ($structure instanceof StructureValue ? $structure->values->of($this->field->name) : null);

        return $value instanceof SimpleValue ? $value : null;
    }

    /** Why it cannot be compared or sorted by as a whole. */
    public static function refusalOf(StructureField|ListField $field): string
    {
        $kind = $field instanceof ListField ? 'list' : 'structure';
        $inner = array_find(iterator_to_array($field instanceof ListField ? $field->fields() : $field->fields), static fn(Field $inner): bool => $inner instanceof SimpleField);

        return \sprintf($inner === null ? '"%s" is a %s, and none of its fields can be named here.' : '"%s" is a %s. Name one of its fields, such as "%1$s.%3$s".', $field->name->value, $kind, $inner?->name->value);
    }

    private static function named(Fields $fields, string $name): SimpleField|StructureField|ListField|null
    {
        $field = array_find(iterator_to_array($fields), static fn(Field $field): bool => $field->name->value === $name);

        return $field instanceof SimpleField || $field instanceof StructureField || $field instanceof ListField ? $field : null;
    }
}
