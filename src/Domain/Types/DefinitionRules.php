<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Document\DecimalFieldDocument;
use App\Domain\Types\Document\DefinitionDocument;
use App\Domain\Types\Document\FieldDocument;
use App\Domain\Types\Document\FieldWithRangeDocument;
use App\Domain\Types\Document\LookupDocument;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Value\OrderedValue;
use App\Domain\Types\Value\ReferenceValue;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/**
 * What a schema cannot state about a definition. It judges the document, because the objects
 * refuse to be built on the first thing wrong.
 */
final class DefinitionRules
{
    /** @var list<MappingError> */
    private array $findings = [];

    private function __construct() {}

    public static function check(DefinitionDocument $document): ErrorReport
    {
        $rules = new self();
        $rules->definition($document);

        return ErrorReport::of(...$rules->findings);
    }

    private function definition(DefinitionDocument $document): void
    {
        if (TypeName::isReserved($document->name)) {
            $this->add('/name', 'definition.reserved_name', 'The name of a type cannot contain a version, such as "_v1".', $document->name);
        }

        $this->fields($document->fields, '/fields');
        $this->deletions($document->fields);
        $filterable = [];

        foreach ($document->fields as $field) {
            if (self::isFilterable($field)) {
                $filterable[$field->name] = $field;
            }
        }

        $this->lookups($document, $filterable);
        $this->unique($document, $filterable);
    }

    /** @param list<FieldDocument> $fields */
    private function deletions(array $fields): void
    {
        $owners = 0;

        foreach ($fields as $index => $field) {
            $at = '/fields/' . $index;
            $this->clearing($field, $at, true);

            if ($field->onDelete === OnDelete::Cascade) {
                if ($field->required !== true) {
                    $this->add($at . '/on_delete', 'definition.cascade_not_possible', 'What is deleted with an object always has to have one: the field needs "required".', 'cascade');
                }

                if (++$owners === 2) {
                    $this->add($at . '/on_delete', 'definition.cascade_not_possible', 'The objects of a type can be deleted with one other object only, and another field already says with which.', 'cascade');
                }
            }

            $inner = $field->of === null || $field->of->kind === 'structure' ? $field->of->fields ?? $field->fields : [$field->of];
            // With a required field inside, clearing never leaves the whole without a value.
            $canBeCleared = $field->required !== true || array_any($inner, static fn(FieldDocument $one): bool => $one->required === true);
            $within = $at . ($field->of === null ? '' : '/of');

            foreach ($inner as $number => $one) {
                $place = $one === $field->of ? $within : $within . '/fields/' . $number;
                $this->clearing($one, $place, $canBeCleared);

                if ($one->onDelete === OnDelete::Cascade) {
                    $this->add($place . '/on_delete', 'definition.cascade_not_possible', 'Only a field of the object itself can say with what it is deleted.', 'cascade');
                }
            }
        }
    }

    /** @param array<string, FieldDocument> $fields the filterable ones by their names */
    private function lookups(DefinitionDocument $document, array $fields): void
    {
        $served = array_map(static fn(LookupDocument $lookup): array => $lookup->names(), $document->lookups);

        foreach ($document->lookups as $index => $lookup) {
            $at = '/lookups/' . $index;
            $first = array_search($lookup->names(), $served, true);

            if ($first !== $index) {
                $this->add($at, 'definition.duplicate_lookup', \sprintf('It has the same fields in the same order as lookup %d.', $first), null);
            }

            $this->lookup($lookup, $at, $fields);
        }
    }

    /** @param array<string, FieldDocument> $fields the filterable ones by their names */
    private function lookup(LookupDocument $lookup, string $at, array $fields): void
    {
        $names = [];

        foreach ($lookup->equal as $number => $name) {
            $names[$at . '/equal/' . $number] = $name;
        }

        if ($lookup->sort !== null) {
            $names[$at . '/sort'] = $lookup->sort;
        }

        if (\count($names) === 1) {
            $this->add($at, 'definition.needless_lookup', 'A lookup needs two fields: one alone is fast already.', null);
        }

        $this->indexed('lookup', $names, $at, $fields);
    }

    /** @param array<string, FieldDocument> $fields the filterable ones by their names */
    private function unique(DefinitionDocument $document, array $fields): void
    {
        $sets = [];

        foreach ($document->unique as $index => $names) {
            $at = '/unique/' . $index;
            $places = [];

            foreach ($names as $number => $name) {
                $places[$at . '/' . $number] = $name;
            }

            $this->indexed('unique', $places, $at, $fields);
            sort($names);
            $first = array_search($names, $sets, true);

            if ($first !== false) {
                $this->add($at, 'definition.duplicate_unique', \sprintf('It has the same fields as entry %d.', $first), null);
            }

            $sets[] = $names;
        }
    }

    /**
     * Fields that have an index together.
     *
     * @param 'lookup'|'unique' $what it is for
     * @param array<string, string> $names by their places
     * @param array<string, FieldDocument> $fields the filterable ones by their names
     */
    private function indexed(string $what, array $names, string $at, array $fields): void
    {
        $characters = 0;

        foreach ($names as $place => $name) {
            if (array_search($name, $names, true) !== $place) {
                $this->add($place, \sprintf('definition.duplicate_%s_field', $what), \sprintf('The field "%s" is named here already.', $name), $name);
            } elseif (!isset($fields[$name])) {
                $this->add($place, \sprintf('definition.no_%s_field', $what), \sprintf('The type itself has no filterable field "%s".', $name), $name);
            } else {
                $characters += self::charactersOf($fields[$name]);
            }
        }

        if ($characters > Lookups::MAX_CHARACTERS) {
            $this->add($at, \sprintf('definition.too_much_%s_text', $what), \sprintf('The fields named here can have %d characters together, counted as for "filterable"; these have %d.', Lookups::MAX_CHARACTERS, $characters), null);
        }
    }

    private function clearing(FieldDocument $field, string $at, bool $canBeCleared): void
    {
        if ($field->onDelete === OnDelete::Clear && ($field->required === true || !$canBeCleared)) {
            $this->add($at . '/on_delete', 'definition.clear_not_possible', 'Without the reference, a value that is required would be missing.', 'clear');
        }
    }

    /** @param list<FieldDocument> $fields */
    private function fields(array $fields, string $within): void
    {
        $seen = [];
        $filterable = 0;
        $searchable = 0;
        $characters = 0;
        $parts = 0;

        foreach ($fields as $index => $field) {
            $at = $within . '/' . $index;

            if (isset($seen[$field->name])) {
                $this->add($at . '/name', 'definition.duplicate_name', \sprintf('"%s" is already the name of field %d.', $field->name, $seen[$field->name]), $field->name);
            }

            $seen[$field->name] ??= $index;

            if (FieldName::isReserved($field->name)) {
                $this->add($at . '/name', 'definition.reserved_name', \sprintf('"%s" is reserved by the store.', $field->name), $field->name);
            }

            if (self::isFilterable($field) && ++$filterable === Fields::MAX_FILTERABLE + 1) {
                $this->add($at . ($field->filterable === null ? '/kind' : '/filterable'), 'definition.too_many_filterable', \sprintf('At most %d fields can be filterable, and every reference is.', Fields::MAX_FILTERABLE), $field->filterable ?? $field->kind);
            }

            if ($field->searchable === true && ++$searchable === Fields::MAX_SEARCHABLE + 1) {
                $this->add($at . '/searchable', 'definition.too_many_searchable', \sprintf('At most %d fields can be searchable.', Fields::MAX_SEARCHABLE), true);
            }

            $characters += $this->field($field, $at);

            if (isset(Field::PARTS[$field->kind]) && ++$parts === Fields::MAX_PARTS + 1) {
                $this->add($at . '/kind', 'definition.too_many_parts', \sprintf('A type has at most %d structures and lists together.', Fields::MAX_PARTS), $field->kind);
            }
        }

        if ($characters > Fields::MAX_FILTERABLE_CHARACTERS) {
            $this->add($within, 'definition.too_much_filterable_text', \sprintf(
                'Filterable texts, by max_length, choices, at %d each, and references, at %d each, can have %d characters together; these have %d.',
                ChoiceOption::MAX_LENGTH,
                ReferenceValue::LENGTH,
                Fields::MAX_FILTERABLE_CHARACTERS,
                $characters,
            ), null);
        }
    }

    /** @return int how many characters it adds to the limit of the filterable ones */
    private function field(FieldDocument $field, string $at): int
    {
        if ($field->minLength !== null && $field->maxLength < $field->minLength) {
            $this->add($at . '/max_length', 'definition.max_below_min', \sprintf('It cannot be below min_length, which is %d.', $field->minLength), $field->maxLength);
        }

        // Without a right scale no limit can be judged.
        if ($field instanceof DecimalFieldDocument && $field->scale > $field->precision) {
            $this->add($at . '/scale', 'definition.scale_over_precision', \sprintf('The scale cannot be greater than the precision, which is %d.', $field->precision), $field->scale);
        } elseif ($field instanceof FieldWithRangeDocument) {
            $this->range($field, $at);
        }

        $this->options($field->options, $at);
        $this->mediaTypes($field->mediaTypes, $at);
        $this->fields($field->fields, $at . '/fields');

        if ($field->of !== null) {
            $this->field($field->of, $at . '/of');
        }

        if ($field->searchable === true && $field->maxLength > TextMaxLength::MAX_SEARCHABLE) {
            $this->add($at . '/max_length', 'definition.too_long_to_search', \sprintf('A searchable text needs a max_length of at most %d.', TextMaxLength::MAX_SEARCHABLE), $field->maxLength);
        }

        if ($field->kind === 'reference' && $field->filterable === false) {
            $this->add($at . '/filterable', 'definition.always_filterable', 'A reference is always filterable, so that what points at an object can be found.', false);
        }

        if ($field->to !== null && TypeName::isReserved($field->to)) {
            $this->add($at . '/to', 'definition.unknown_type', 'No type can have a version, such as "_v1", in its name.', $field->to);
        }

        return self::isFilterable($field) ? $this->filterable($field, $at) : 0;
    }

    private static function isFilterable(FieldDocument $field): bool
    {
        return $field->filterable ?? $field->kind === 'reference';
    }

    /** @return int how many characters it adds to the limit of them all */
    private function filterable(FieldDocument $field, string $at): int
    {
        if (\in_array($field->kind, ['external_address', 'file'], true)) {
            $this->add($at . '/filterable', 'definition.not_filterable', \sprintf('A field of the kind "%s" cannot be filterable.', $field->kind), true);
        }

        if ($field->kind === 'text' && $field->maxLength > TextMaxLength::MAX_FILTERABLE) {
            $this->add($at . '/max_length', 'definition.too_long_to_filter', \sprintf('A filterable text needs a max_length of at most %d.', TextMaxLength::MAX_FILTERABLE), $field->maxLength);
        }

        return self::charactersOf($field);
    }

    private static function charactersOf(FieldDocument $field): int
    {
        return match ($field->kind) {
            'text' => min($field->maxLength, TextMaxLength::MAX_FILTERABLE),
            'choice' => ChoiceOption::MAX_LENGTH,
            'reference' => ReferenceValue::LENGTH,
            default => 0,
        };
    }

    private function range(FieldWithRangeDocument $field, string $at): void
    {
        $min = $this->limit($field->lowest(...), $at . '/min');
        $max = $this->limit($field->highest(...), $at . '/max');

        if ($min !== null && $max?->isBelow($min) === true) {
            $this->add($at . '/max', 'definition.max_below_min', \sprintf('It cannot be below min, which is %s.', $min->value), $max->value);
        }
    }

    /** @param \Closure(): ?OrderedValue $read */
    private function limit(\Closure $read, string $at): ?OrderedValue
    {
        try {
            return $read();
        } catch (ValueNotValid $refusal) {
            $this->add($at, 'definition.limit_not_valid', $refusal->getMessage(), null);

            return null;
        }
    }

    /** @param list<string> $options */
    private function options(array $options, string $at): void
    {
        $seen = [];

        foreach ($options as $index => $option) {
            if (isset($seen[$option])) {
                $this->add($at . '/options/' . $index, 'definition.duplicate_option', \sprintf('It is the same as option %d.', $seen[$option]), $option);
            }

            $seen[$option] ??= $index;

            if (!ChoiceOption::isValid($option)) {
                $this->add($at . '/options/' . $index, 'definition.option_not_valid', \sprintf('An option has 1 to %d characters and no control characters.', ChoiceOption::MAX_LENGTH), $option);
            }
        }
    }

    /** @param list<string> $types */
    private function mediaTypes(array $types, string $at): void
    {
        $seen = [];

        foreach ($types as $index => $type) {
            if (isset($seen[$type])) {
                $this->add($at . '/media_types/' . $index, 'definition.duplicate_media_type', \sprintf('It is the same as media type %d.', $seen[$type]), $type);
            }

            $seen[$type] ??= $index;
        }
    }

    private function add(string $pointer, string $code, string $message, string|int|bool|null $input): void
    {
        $this->findings[] = new MappingError(JsonPointer::fromString($pointer), $code, $message, $input);
    }
}
