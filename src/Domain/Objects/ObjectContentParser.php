<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\MaskedValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\Error\MappingFailed;
use Ingot\JsonPointer;
use Ingot\Source;
use Ingot\Tree\JsonNode;

final class ObjectContentParser
{
    /** One for each of a few hundred thousand unknown members would not fit in memory. */
    public const int MAX_FINDINGS = 1000;

    /** @var list<MappingError> */
    private array $findings = [];

    private function __construct(private readonly bool $strict) {}

    /** @throws ObjectNotValid with everything that is wrong */
    public static function parse(Fields $fields, string $json): ObjectContent
    {
        return self::read($fields, self::document($json));
    }

    /** @throws ObjectNotValid when it has too many values, or is no JSON */
    public static function document(string $json): JsonNode
    {
        if (self::countValues($json) > ObjectContent::MAX_VALUES) {
            throw new ObjectNotValid(ErrorReport::of(
                new MappingError(JsonPointer::root(), 'object.too_many_values', \sprintf('A document has at most %d values.', ObjectContent::MAX_VALUES)),
            ));
        }

        try {
            return JsonNode::of(Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new ObjectNotValid($refusal->report());
        }
    }

    /**
     * As parse(), for a document that is decoded already and not too large.
     *
     * @throws ObjectNotValid
     */
    public static function read(Fields $fields, JsonNode $document): ObjectContent
    {
        $parser = new self(true);

        try {
            $values = $parser->values($fields, $document);
        } catch (MappingFailed $refusal) {
            throw new ObjectNotValid($refusal->report());
        }

        if ($parser->findings !== []) {
            throw new ObjectNotValid(ErrorReport::of(...$parser->findings));
        }

        return new ObjectContent($fields, ...$values);
    }

    /**
     * What somebody sees of a stored content. A masked value gets no further than here, and what the fields do not name is passed over.
     *
     * @param Fields $fields as somebody sees them
     *
     * @throws ObjectNotValid
     */
    public static function shown(Fields $fields, string $json): ObjectContent
    {
        $parser = new self(false);
        $values = $parser->values($fields, JsonNode::of(Source::json($json)));

        return $parser->findings === [] ? new ObjectContent($fields, ...$values) : throw new ObjectNotValid(ErrorReport::of(...$parser->findings));
    }

    /**
     * @param bool $complete whether a required field has to have a value
     *
     * @return list<NamedValue>
     *
     * @throws MappingFailed when it is not an object
     * @throws ObjectNotValid when there are too many findings to go on
     */
    private function values(Fields $fields, JsonNode $document, bool $complete = true): array
    {
        $members = $document->map();
        $values = [];

        foreach ($fields as $field) {
            $name = $field->name->value;
            $member = $members[$name] ?? null;
            unset($members[$name]);
            $refused = \count($this->findings);
            $value = $member === null || $member->isNull() ? null : $this->value($field, $member);

            if ($value !== null) {
                $values[] = new NamedValue($field->name, $value);
            } elseif ($complete && $field->required && \count($this->findings) === $refused) {
                $this->refuse($document->path()->append($name), 'object.required', 'The field has to have a value.');
            }
        }

        foreach ($this->strict ? $members : [] as $member) {
            $this->refuse($member->path(), 'object.unknown_field', 'The type has no such field.');
        }

        return $values;
    }

    private function value(Field $field, JsonNode $member): ?FieldValue
    {
        try {
            return match (true) {
                $field instanceof SimpleField => $field->read($member),
                $field instanceof MaskedField => $this->masked($field, $member),
                $field instanceof StructureField => $this->structure($field, $member),
                $field instanceof ListField => $this->list($field, $member),
                default => throw new \LogicException(\sprintf('No value for a field of class %s.', $field::class)),
            };
        } catch (MappingFailed $refusal) {
            $this->add(...$refusal->report()->errors);
        } catch (ValueNotValid $refusal) {
            $this->refuse($member->path(), 'object.value_not_valid', $refusal->getMessage());
        }

        return null;
    }

    private function structure(StructureField $field, JsonNode $member): ?StructureValue
    {
        $refused = \count($this->findings);
        // Without any value there is no structure, so none of its fields is missing.
        $complete = array_any((array) $member->raw(), static fn(mixed $value): bool => $value !== null);
        $values = $this->values($field->fields, $member, $complete);

        return $values === [] || \count($this->findings) > $refused ? null : new StructureValue(new FieldValues($field->fields, ...$values));
    }

    /**
     * @throws MappingFailed when it is not a list
     * @throws ValueNotValid when it has too many entries
     */
    private function list(ListField $field, JsonNode $member): ?ListValue
    {
        $given = $member->list();
        $field->maxItems->check(\count($given));
        $before = \count($this->findings);
        $entries = [];

        foreach ($given as $entry) {
            $refused = \count($this->findings);
            $value = $entry->isNull() ? null : $this->value($field->of, $entry);

            if ($value !== null) {
                $entries[] = $value;
            } elseif ($this->strict && \count($this->findings) === $refused) {
                $this->refuse($entry->path(), 'object.empty_entry', 'An entry has to have a value.');
            }
        }

        return $entries === [] || \count($this->findings) > $before ? null : new ListValue($field->maxItems, ...$entries);
    }

    private function masked(MaskedField $field, JsonNode $member): ?MaskedValue
    {
        return $field->field instanceof SimpleField
            ? $field->mask($member->raw())
            : ($this->value($field->field, $member) === null ? null : $field->mask(null));
    }

    /** Before they are decoded, because small ones take a hundred times their length. */
    public static function countValues(string $json): int
    {
        // Texts may hold any of these characters. Without the escaped quotes, each text ends at the next quote.
        $structure = preg_replace('/"[^"]*+"?/', '', strtr($json, ['\\\\' => '', '\\"' => ''])) ?? $json;

        return substr_count($structure, '{') + substr_count($structure, '[') + substr_count($structure, ',');
    }

    private function refuse(JsonPointer $at, string $code, string $message): void
    {
        $this->add(new MappingError($at, $code, $message));
    }

    private function add(MappingError ...$findings): void
    {
        foreach ($findings as $finding) {
            $this->findings[] = $finding;
        }

        if (\count($this->findings) >= self::MAX_FINDINGS) {
            throw new ObjectNotValid(ErrorReport::of(...$this->findings));
        }
    }
}
