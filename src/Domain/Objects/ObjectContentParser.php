<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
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
    /** A finding for each of a few hundred thousand unknown members does not fit in memory. */
    private const int MAX_MEMBERS = 1000;

    /** Decoded, a list of small lists takes a hundred times its length. */
    private const int MAX_OBJECTS_AND_LISTS = 20_000;

    /** @var list<MappingError> */
    private array $findings = [];

    private function __construct() {}

    /** @throws ObjectNotValid with everything that is wrong */
    public static function parse(Fields $fields, string $json): ObjectContent
    {
        $parser = new self();

        if (self::hasTooManyObjects($json)) {
            $parser->refuse(JsonPointer::root(), 'object.too_many_nested', \sprintf('A document has at most %d objects and lists.', self::MAX_OBJECTS_AND_LISTS));

            throw new ObjectNotValid(ErrorReport::of(...$parser->findings));
        }

        try {
            $values = $parser->values($fields, JsonNode::of(Source::json($json)));
        } catch (MappingFailed $refusal) {
            throw new ObjectNotValid($refusal->report());
        }

        if ($parser->findings !== []) {
            throw new ObjectNotValid(ErrorReport::of(...$parser->findings));
        }

        return new ObjectContent($fields, ...$values);
    }

    /**
     * @param bool $complete whether a required field has to have a value
     *
     * @return list<NamedValue>
     *
     * @throws MappingFailed when it is not an object
     */
    private function values(Fields $fields, JsonNode $document, bool $complete = true): array
    {
        if (\count((array) $document->raw()) > self::MAX_MEMBERS) {
            $this->refuse($document->path(), 'object.too_many_members', \sprintf('An object has at most %d members.', self::MAX_MEMBERS));

            return [];
        }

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

        foreach ($members as $member) {
            $this->refuse($member->path(), 'object.unknown_field', 'The type has no such field.');
        }

        return $values;
    }

    private function value(Field $field, JsonNode $member): ?FieldValue
    {
        try {
            return match (true) {
                $field instanceof SimpleField => $field->read($member),
                $field instanceof StructureField => $this->structure($field, $member),
                default => throw new \LogicException(\sprintf('No value for a field of class %s.', $field::class)),
            };
        } catch (MappingFailed $refusal) {
            array_push($this->findings, ...$refusal->report()->errors);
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

    private static function hasTooManyObjects(string $json): bool
    {
        // Texts may hold any number of brackets. Without the escaped quotes, each text ends at the next quote.
        $structure = preg_replace('/"[^"]*+"?/', '', strtr($json, ['\\\\' => '', '\\"' => ''])) ?? $json;

        return substr_count($structure, '{') + substr_count($structure, '[') > self::MAX_OBJECTS_AND_LISTS;
    }

    private function refuse(JsonPointer $at, string $code, string $message): void
    {
        $this->findings[] = new MappingError($at, $code, $message);
    }
}
