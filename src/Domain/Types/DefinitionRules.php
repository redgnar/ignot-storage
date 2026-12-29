<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\TextField;
use Ingot\Validation\ObjectValidator;
use Ingot\Validation\ValidationContext;

/**
 * What a schema cannot state about a definition.
 *
 * @implements ObjectValidator<TypeDefinition>
 */
final class DefinitionRules implements ObjectValidator
{
    /** Columns of a generated table that are not fields. */
    private const array STORE_COLUMNS = ['id', 'owner_id', 'archived_at', 'archive_rule'];

    /** Names a database keeps for itself, even quoted: PostgreSQL first, then MariaDB. */
    private const array DATABASE_COLUMNS = [
        'xmin', 'xmax', 'cmin', 'cmax', 'ctid', 'tableoid',
        'db_row_id', 'db_trx_id', 'db_roll_ptr', 'fts_doc_id',
    ];

    /** Words of the expression language: a field of that name could never be filtered on. */
    private const array EXPRESSION_WORDS = ['and', 'or', 'xor', 'not', 'in', 'contains', 'matches', 'starts', 'ends', 'true', 'false', 'null'];

    public function validate(object $object, ValidationContext $context): void
    {
        // data_a_v1_b_v1_c would be both field c of type a_v1_b and field b_v1_c of type a.
        if (preg_match('/_v\d+(_|$)/', $object->name) === 1) {
            $context->addError('/name', 'definition.reserved_name', 'The name of a type cannot contain a version, such as "_v1".', $object->name);
        }

        $seen = [];
        $filterable = 0;
        $characters = 0;

        foreach ($object->fields as $index => $field) {
            $at = '/fields/' . $index;

            if (isset($seen[$field->name])) {
                $context->addError($at . '/name', 'definition.duplicate_name', \sprintf('"%s" is already the name of field %d.', $field->name, $seen[$field->name]), $field->name);
            }

            $seen[$field->name] ??= $index;

            if (\in_array($field->name, [...self::STORE_COLUMNS, ...self::DATABASE_COLUMNS, ...self::EXPRESSION_WORDS], true)) {
                $context->addError($at . '/name', 'definition.reserved_name', \sprintf('"%s" is reserved by the store.', $field->name), $field->name);
            }

            if ($field->filterable && ++$filterable === TypeDefinition::MAX_FILTERABLE_FIELDS + 1) {
                $context->addError($at . '/filterable', 'definition.too_many_filterable', \sprintf('At most %d fields can be filterable.', TypeDefinition::MAX_FILTERABLE_FIELDS), true);
            }

            $characters += $field->filterable ? self::characters($field) : 0;
            $this->field($field, $at, $context);
        }

        if ($characters > TypeDefinition::MAX_FILTERABLE_CHARACTERS) {
            $context->addError('/fields', 'definition.too_much_filterable_text', \sprintf(
                'Filterable texts, by max_length, and choices, at %d each, can have %d characters together; these have %d.',
                ChoiceField::MAX_OPTION_LENGTH,
                TypeDefinition::MAX_FILTERABLE_CHARACTERS,
                $characters,
            ));
        }
    }

    private static function characters(Field $field): int
    {
        return match (true) {
            $field instanceof TextField => min($field->maxLength, TextField::MAX_FILTERABLE_LENGTH),
            $field instanceof ChoiceField => ChoiceField::MAX_OPTION_LENGTH,
            default => 0,
        };
    }

    private function field(Field $field, string $at, ValidationContext $context): void
    {
        if ($field instanceof TextField && $field->filterable && $field->maxLength > TextField::MAX_FILTERABLE_LENGTH) {
            $context->addError($at . '/max_length', 'definition.too_long_to_filter', \sprintf('A filterable text needs a max_length of at most %d.', TextField::MAX_FILTERABLE_LENGTH), $field->maxLength);
        }

        if ($field instanceof ExternalAddressField && $field->filterable) {
            $context->addError($at . '/filterable', 'definition.not_filterable', 'An external address cannot be filterable.', true);
        }

        if ($field instanceof DecimalField && $field->scale > $field->precision) {
            $context->addError($at . '/scale', 'definition.scale_over_precision', \sprintf('The scale cannot be greater than the precision, which is %d.', $field->precision), $field->scale);
        }

        if ($field instanceof ChoiceField) {
            $seen = [];

            foreach ($field->options as $index => $option) {
                if (isset($seen[$option])) {
                    $context->addError($at . '/options/' . $index, 'definition.duplicate_option', \sprintf('It is the same as option %d.', $seen[$option]), $option);
                }

                $seen[$option] ??= $index;

                if (preg_match(\sprintf('/^\P{Cc}{1,%d}$/Du', ChoiceField::MAX_OPTION_LENGTH), $option) !== 1) {
                    $context->addError($at . '/options/' . $index, 'definition.option_not_valid', \sprintf('An option has 1 to %d characters and no control characters.', ChoiceField::MAX_OPTION_LENGTH), $option);
                }
            }
        }
    }
}
