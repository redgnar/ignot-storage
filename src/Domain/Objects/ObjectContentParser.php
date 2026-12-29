<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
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
    private const int MAX_NESTED_BYTES = 512 * 1024;

    /** @throws ObjectNotValid with everything that is wrong */
    public static function parse(Fields $fields, string $json): ObjectContent
    {
        $members = self::members($json);
        $values = $findings = [];

        foreach ($fields as $field) {
            $name = $field->name->value;
            $member = $members[$name] ?? null;
            unset($members[$name]);

            if ($member === null || $member->isNull()) {
                if ($field->required) {
                    $findings[] = new MappingError(JsonPointer::root()->append($name), 'object.required', 'The field has to have a value.');
                }

                continue;
            }

            try {
                $values[] = new NamedValue($field->name, $field->read($member));
            } catch (MappingFailed $refusal) {
                array_push($findings, ...$refusal->report()->errors);
            } catch (ValueNotValid $refusal) {
                $findings[] = new MappingError($member->path(), 'object.value_not_valid', $refusal->getMessage());
            }
        }

        foreach ($members as $member) {
            $findings[] = new MappingError($member->path(), 'object.unknown_field', 'The type has no such field.');
        }

        if ($findings !== []) {
            throw new ObjectNotValid(ErrorReport::of(...$findings));
        }

        return new ObjectContent($fields, ...$values);
    }

    /** @return array<array-key, JsonNode> */
    private static function members(string $json): array
    {
        if (\strlen($json) > self::MAX_NESTED_BYTES && !json_validate($json, 2) && json_last_error() === \JSON_ERROR_DEPTH) {
            throw new ObjectNotValid(ErrorReport::of(
                new MappingError(JsonPointer::root(), 'object.nested_value', 'No field holds an object or a list.'),
            ));
        }

        try {
            $document = JsonNode::of(Source::json($json));

            if (\count((array) $document->raw()) > self::MAX_MEMBERS) {
                throw new ObjectNotValid(ErrorReport::of(
                    new MappingError($document->path(), 'object.too_many_members', \sprintf('An object has at most %d members.', self::MAX_MEMBERS)),
                ));
            }

            return $document->map();
        } catch (MappingFailed $refusal) {
            throw new ObjectNotValid($refusal->report());
        }
    }
}
