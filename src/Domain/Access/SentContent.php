<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\MaskedValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\Error\MappingFailed;
use Ingot\JsonPointer;
use Ingot\Source;
use Ingot\Tree\JsonNode;

/** Puts what somebody sent over what is stored, and lets them change only what their rule allows. */
final class SentContent
{
    /** @var list<MappingError> */
    private array $findings = [];

    private bool $keepsSomething = false;

    private function __construct(private readonly TypeRule $rule) {}

    /**
     * @param Fields $fields every field of the type
     * @param ObjectContent|null $stored null for a new object
     *
     * @return ObjectContent the whole one, with what was not theirs to change
     *
     * @throws ObjectNotValid with everything that is wrong
     */
    public static function over(TypeRule $rule, Fields $fields, ?ObjectContent $stored, string $json): ObjectContent
    {
        $sent = ObjectContentParser::document($json);

        if (!$sent->raw() instanceof \stdClass) {
            return ObjectContentParser::read($fields, $sent);
        }

        $visible = $rule->shown($fields);
        $former = $stored?->toJson() ?? '{}';
        $self = new self($rule);
        $whole = $self->merged($fields, $visible, $visible === null ? null : ObjectContentParser::shown($visible, $former)->values, self::members(json_decode($former)), self::members($sent->raw()), JsonPointer::root());

        try {
            $content = ObjectContentParser::read($fields, JsonNode::of(Source::array((object) $whole)));
        } catch (ObjectNotValid $refusal) {
            throw new ObjectNotValid(ErrorReport::of(...$self->findings)->merge($refusal->findings));
        }

        if ($self->findings !== []) {
            throw new ObjectNotValid(ErrorReport::of(...$self->findings));
        }

        return $self->keepsSomething ? self::fitting($content) : $content;
    }

    /** @throws ObjectNotValid */
    private static function fitting(ObjectContent $content): ObjectContent
    {
        $json = $content->toJson();

        return \strlen($json) <= ObjectContent::MAX_BYTES && ObjectContentParser::countValues($json) <= ObjectContent::MAX_VALUES
            ? $content
            : throw new ObjectNotValid(ErrorReport::of(new MappingError(JsonPointer::root(), 'object.too_large', 'The object would become too large.')));
    }

    /**
     * @param Fields|null $visible what is seen of the fields, null for nothing
     * @param FieldValues|null $shown the values of those
     * @param array<array-key, mixed> $stored
     * @param array<array-key, mixed> $sent
     * @param JsonPointer $within the structure they are in
     *
     * @return array<array-key, mixed>
     */
    private function merged(Fields $fields, ?Fields $visible, ?FieldValues $shown, array $stored, array $sent, JsonPointer $within): array
    {
        $whole = [];

        foreach ($fields as $field) {
            $name = $field->name->value;
            $at = $within->append($name);
            $seen = $visible?->named($field->name);

            if ($seen === null) {
                // Its name stays among what was sent, and is refused like any other nobody knows.
                $this->keep($whole, $name, $stored);

                continue;
            }

            $member = $sent[$name] ?? null;
            $isSent = \array_key_exists($name, $sent);
            unset($sent[$name]);
            $value = $shown?->of($field->name);

            if (!$this->isWritable($field, $at)) {
                if ($isSent && !self::isShownAs($seen, $value, $member)) {
                    $this->refuse($at, 'object.not_writable', 'It cannot be changed with this access token. Leave it out, or send it as it was read.');
                }

                $this->keep($whole, $name, $stored);
            } elseif ($field instanceof StructureField && $seen instanceof StructureField && ($member === null || $member instanceof \stdClass)) {
                $inside = $this->structure($field, $seen, $value, self::members($stored[$name] ?? null), self::members($member), $at);

                if ($inside !== []) {
                    $whole[$name] = (object) $inside;
                }
            } elseif ($isSent) {
                $whole[$name] = $member;
            }
        }

        foreach (array_keys($sent) as $name) {
            $this->refuse($within->append((string) $name), 'object.unknown_field', 'The type has no such field.');
        }

        return $whole;
    }

    /**
     * @param array<array-key, mixed> $stored
     * @param array<array-key, mixed> $sent
     *
     * @return array<array-key, mixed>
     */
    private function structure(StructureField $field, StructureField $seen, ?FieldValue $shown, array $stored, array $sent, JsonPointer $at): array
    {
        $shown = $shown instanceof StructureValue ? $shown->values : null;
        $inside = $this->merged($field->fields, $seen->fields, $shown, $stored, $sent, $at);
        $isClosed = $isKept = false;
        $required = [];

        foreach ($field->fields as $part) {
            $name = $part->name->value;

            if (!$this->isWritable($part, $at->append($name))) {
                $isClosed = true;
                $isKept = $isKept || $shown?->of($part->name) !== null;
            } elseif (($inside[$name] ?? null) !== null) {
                return $inside;
            } elseif ($part->required) {
                $required[] = $at->append($name);
            }
        }

        // Whether something hidden is left in it is not said: emptying it is refused in both cases.
        if ($shown !== null && $isClosed && ($required !== [] || ($field->required && !$isKept))) {
            foreach ($required as $missing) {
                $this->refuse($missing, 'object.required', 'The field has to have a value.');
            }

            return [];
        }

        return $inside;
    }

    private function isWritable(Field $field, JsonPointer $at): bool
    {
        return $this->rule->visibilityOf(implode('.', $at->segments), $field) === Visibility::Write;
    }

    /**
     * @param array<array-key, mixed> $whole
     * @param array<array-key, mixed> $stored
     */
    private function keep(array &$whole, string $name, array $stored): void
    {
        if (isset($stored[$name])) {
            $whole[$name] = $stored[$name];
            $this->keepsSomething = true;
        }
    }

    /** Whether what was sent is what they have read. */
    private static function isShownAs(Field $field, ?FieldValue $shown, mixed $sent): bool
    {
        if ($shown === null || $shown instanceof MaskedValue) {
            return $shown === null ? self::isNothing($field, $sent) : $sent === $shown->toJson();
        }

        if ($field instanceof StructureField) {
            return $shown instanceof StructureValue && $sent instanceof \stdClass && self::areShownAs($field->fields, $shown->values, get_object_vars($sent));
        }

        if ($field instanceof ListField) {
            return $shown instanceof ListValue && \is_array($sent) && \count($sent) === \count($shown->entries)
                && array_all($shown->entries, static fn(FieldValue $entry, int $position): bool => self::isShownAs($field->of, $entry, $sent[$position]));
        }

        try {
            return $field instanceof SimpleField && $sent !== null && $field->read(JsonNode::of(Source::array([$sent]))->get('/0'))->equals($shown);
        } catch (MappingFailed|ValueNotValid) {
            return false;
        }
    }

    /** @param array<array-key, mixed> $sent */
    private static function areShownAs(Fields $fields, FieldValues $shown, array $sent): bool
    {
        foreach ($fields as $field) {
            $name = $field->name->value;

            if (!self::isShownAs($field, $shown->of($field->name), $sent[$name] ?? null)) {
                return false;
            }

            unset($sent[$name]);
        }

        return $sent === [];
    }

    /** Empty structures and lists have no value either, as in a whole content. */
    private static function isNothing(Field $field, mixed $sent): bool
    {
        return $sent === null
            || ($sent === [] && $field instanceof ListField)
            || ($sent instanceof \stdClass && $field instanceof StructureField && array_all(get_object_vars($sent), static fn(mixed $one): bool => $one === null));
    }

    /** @return array<array-key, mixed> */
    private static function members(mixed $raw): array
    {
        return $raw instanceof \stdClass ? get_object_vars($raw) : [];
    }

    private function refuse(JsonPointer $at, string $code, string $message): void
    {
        $this->findings[] = new MappingError($at, $code, $message);

        if (\count($this->findings) >= ObjectContentParser::MAX_FINDINGS) {
            throw new ObjectNotValid(ErrorReport::of(...$this->findings));
        }
    }
}
