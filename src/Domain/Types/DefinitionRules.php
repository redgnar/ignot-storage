<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\Option;
use App\Domain\Types\Field\TextField;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/**
 * What a schema cannot state about a definition. It judges the document, because the objects
 * refuse to be built on the first thing wrong.
 *
 * @phpstan-type FieldDocument object{
 *     name: string, kind: string, filterable?: bool, max_length?: int,
 *     precision?: int, scale?: int, options?: list<string>,
 * }
 */
final class DefinitionRules
{
    /** @var list<MappingError> */
    private array $findings = [];

    private function __construct() {}

    /** @param object $document one that the schemas accept */
    public static function check(object $document): ErrorReport
    {
        /** @var object{name: string, fields: list<FieldDocument>} $document */
        $rules = new self();
        $rules->definition($document);

        return ErrorReport::of(...$rules->findings);
    }

    /** @param object{name: string, fields: list<FieldDocument>} $document */
    private function definition(object $document): void
    {
        if (TypeName::isReserved($document->name)) {
            $this->add('/name', 'definition.reserved_name', 'The name of a type cannot contain a version, such as "_v1".', $document->name);
        }

        $seen = [];
        $filterable = 0;
        $characters = 0;

        foreach ($document->fields as $index => $field) {
            $at = '/fields/' . $index;

            if (isset($seen[$field->name])) {
                $this->add($at . '/name', 'definition.duplicate_name', \sprintf('"%s" is already the name of field %d.', $field->name, $seen[$field->name]), $field->name);
            }

            $seen[$field->name] ??= $index;

            if (FieldName::isReserved($field->name)) {
                $this->add($at . '/name', 'definition.reserved_name', \sprintf('"%s" is reserved by the store.', $field->name), $field->name);
            }

            if ($field->filterable ?? false) {
                $characters += $this->filterable($field, $at);

                if (++$filterable === Fields::MAX_FILTERABLE + 1) {
                    $this->add($at . '/filterable', 'definition.too_many_filterable', \sprintf('At most %d fields can be filterable.', Fields::MAX_FILTERABLE), true);
                }
            }

            if (isset($field->precision, $field->scale) && $field->scale > $field->precision) {
                $this->add($at . '/scale', 'definition.scale_over_precision', \sprintf('The scale cannot be greater than the precision, which is %d.', $field->precision), $field->scale);
            }

            $this->options($field->options ?? [], $at);
        }

        if ($characters > Fields::MAX_FILTERABLE_CHARACTERS) {
            $this->add('/fields', 'definition.too_much_filterable_text', \sprintf(
                'Filterable texts, by max_length, and choices, at %d each, can have %d characters together; these have %d.',
                Option::MAX_LENGTH,
                Fields::MAX_FILTERABLE_CHARACTERS,
                $characters,
            ), null);
        }
    }

    /**
     * @param FieldDocument $field
     *
     * @return int how many characters it adds to the limit of them all
     */
    private function filterable(object $field, string $at): int
    {
        if ($field->kind === 'external_address') {
            $this->add($at . '/filterable', 'definition.not_filterable', 'An external address cannot be filterable.', true);
        }

        if ($field->kind !== 'text') {
            return $field->kind === 'choice' ? Option::MAX_LENGTH : 0;
        }

        $length = $field->max_length ?? TextField::MAX_LENGTH;

        if ($length > TextField::MAX_FILTERABLE_LENGTH) {
            $this->add($at . '/max_length', 'definition.too_long_to_filter', \sprintf('A filterable text needs a max_length of at most %d.', TextField::MAX_FILTERABLE_LENGTH), $length);
        }

        return min($length, TextField::MAX_FILTERABLE_LENGTH);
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

            if (!Option::isValid($option)) {
                $this->add($at . '/options/' . $index, 'definition.option_not_valid', \sprintf('An option has 1 to %d characters and no control characters.', Option::MAX_LENGTH), $option);
            }
        }
    }

    private function add(string $pointer, string $code, string $message, mixed $input): void
    {
        $this->findings[] = new MappingError(JsonPointer::fromString($pointer), $code, $message, $input);
    }
}
