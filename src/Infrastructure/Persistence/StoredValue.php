<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\SimpleValue;
use Doctrine\DBAL\ParameterType;
use Ingot\Source;
use Ingot\Tree\JsonNode;

/** What a column of a data table holds. */
final class StoredValue
{
    public static function of(?SimpleValue $value): string|int|bool|null
    {
        return $value instanceof DateTimeValue ? strtr((string) $value->value, ['T' => ' ', 'Z' => '']) : $value?->value;
    }

    public static function type(string|int|bool|null $stored): ParameterType
    {
        return match (true) {
            \is_int($stored) => ParameterType::INTEGER,
            \is_bool($stored) => ParameterType::BOOLEAN,
            default => ParameterType::STRING,
        };
    }

    /** The field reads it like a value from a document. */
    public static function read(SimpleField $field, string|int|float|bool $stored): SimpleValue
    {
        $json = match (true) {
            $field instanceof IntegerField => (int) $stored,
            $field instanceof DecimalField => (float) $stored,
            $field instanceof BooleanField => (bool) $stored,
            // PHP reads a "Z" twenty times slower than an offset, which a page of moments would feel.
            $field instanceof DateTimeField => str_replace(' ', 'T', (string) $stored) . '+00:00',
            default => (string) $stored,
        };

        return $field->read(JsonNode::of(Source::array([$json]))->get('/0'));
    }
}
