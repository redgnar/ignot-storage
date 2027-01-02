<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\VisibleType;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Value\ExternalAddressValue;

/** The JSON Schema of the content of an object, as somebody gets it who selects nothing. */
final readonly class VisibleSchema
{
    public const string MEDIA_TYPE = 'application/schema+json';

    public static function write(VisibleType $visible): string
    {
        $definition = $visible->type->definition;

        return json_encode([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => $definition->name->value,
            'description' => $definition->description->value,
        ] + self::members($definition->fields), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private static function members(Fields $fields): array
    {
        $properties = [];

        foreach ($fields as $field) {
            $properties[$field->name->value] = (self::canBeNull($field) ? self::orNull(self::value($field)) : self::value($field)) + self::about($field);
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)];
    }

    /**
     * An entry leaves out what has no value, and keeps a value that is masked.
     *
     * @return array<string, mixed>
     */
    private static function entry(StructureField $structure): array
    {
        $properties = $required = [];

        foreach ($structure->fields as $field) {
            $name = $field->name->value;
            $properties[$name] = ($field instanceof MaskedField && self::hidesSome($field) ? self::orNull(self::value($field)) : self::value($field)) + self::about($field);

            if ($field->required) {
                $required[] = $name;
            }
        }

        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /** @return array{description: string, deprecated?: true} */
    private static function about(Field $field): array
    {
        return $field->deprecated === null
            ? ['description' => $field->description->value]
            : ['description' => \sprintf('%s Deprecated: %s', $field->description->value, $field->deprecated->value), 'deprecated' => true];
    }

    private static function canBeNull(Field $field): bool
    {
        return match (true) {
            $field instanceof ListField => false,
            $field instanceof MaskedField => !$field->required || self::hidesSome($field),
            default => !$field->required,
        };
    }

    /** Whether nothing at all can be left of a value that is there. */
    private static function hidesSome(MaskedField $field): bool
    {
        return match ($field->shows()) {
            MaskedPart::Nothing => true,
            MaskedPart::Year => false,
            MaskedPart::LastCharacters => !$field->field instanceof TextField || $field->field->minLength->value < MaskedField::LEAST_CHARACTERS,
        };
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function orNull(array $schema): array
    {
        if ($schema['type'] !== 'null') {
            $schema['type'] = [...(array) $schema['type'], 'null'];
        }

        if (\is_array($schema['enum'] ?? null)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /** @return array<string, mixed> with the "type" of a value that is there */
    private static function value(Field $field): array
    {
        return match (true) {
            $field instanceof TextField => ['type' => 'string'] + ($field->minLength->value === 0 ? [] : ['minLength' => $field->minLength->value]) + ['maxLength' => $field->maxLength->value],
            $field instanceof IntegerField => self::range('integer', $field->min?->value, $field->max?->value),
            $field instanceof DecimalField => self::range('number', $field->min?->value, $field->max?->value),
            $field instanceof DateField => ['type' => 'string', 'format' => 'date'],
            $field instanceof DateTimeField => ['type' => 'string', 'format' => 'date-time'],
            $field instanceof BooleanField => ['type' => 'boolean'],
            $field instanceof ChoiceField => ['type' => 'string', 'enum' => array_map(static fn(ChoiceOption $option): string => $option->value, iterator_to_array($field->options, false))],
            $field instanceof ExternalAddressField => ['type' => 'string', 'maxLength' => ExternalAddressValue::MAX_LENGTH],
            $field instanceof ReferenceField, $field instanceof FileField => ['type' => 'string', 'format' => 'uuid'],
            $field instanceof StructureField => self::members($field->fields),
            $field instanceof ListField => ['type' => 'array', 'items' => $field->of instanceof StructureField ? self::entry($field->of) : self::value($field->of)]
                + ($field->required ? ['minItems' => 1] : []) + ['maxItems' => $field->maxItems->value],
            $field instanceof MaskedField => self::masked($field),
            default => throw new \LogicException(\sprintf('No schema for a field of class %s.', $field::class)),
        };
    }

    /** @return array<string, mixed> */
    private static function masked(MaskedField $field): array
    {
        return match (true) {
            // Without any entry it is the empty list it is to everybody.
            $field->field instanceof ListField && !$field->required => ['type' => 'array', 'maxItems' => 0],
            $field->shows() === MaskedPart::LastCharacters => ['type' => 'string', 'pattern' => \sprintf('^…[\s\S]{%d}$', MaskedField::SHOWN_CHARACTERS)],
            $field->shows() === MaskedPart::Year => ['type' => 'string', 'pattern' => '^[0-9]{4}$'],
            default => ['type' => 'null'],
        };
    }

    /** @return array<string, mixed> */
    private static function range(string $type, string|int|float|bool|null $min, string|int|float|bool|null $max): array
    {
        return ['type' => $type] + array_filter(['minimum' => $min, 'maximum' => $max], static fn(mixed $limit): bool => $limit !== null);
    }
}
