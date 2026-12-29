<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\FieldValue;

/** What a column of a data table holds. */
final class StoredValue
{
    public static function of(?FieldValue $value): string|int|bool|null
    {
        return $value instanceof DateTimeValue ? strtr((string) $value->value, ['T' => ' ', 'Z' => '']) : $value?->value;
    }

    /** As the field takes it in a document. */
    public static function toJson(Field $field, string|int|float|bool $stored): string|int|float|bool
    {
        return match (true) {
            $field instanceof IntegerField => (int) $stored,
            $field instanceof DecimalField => (float) $stored,
            $field instanceof BooleanField => (bool) $stored,
            $field instanceof DateTimeField => str_replace(' ', 'T', (string) $stored) . 'Z',
            default => (string) $stored,
        };
    }
}
