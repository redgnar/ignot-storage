<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\SimpleField;

/** What a part of a formula is. */
enum FormulaKind: string
{
    case Text = 'a text';
    case Number = 'a number';
    case Boolean = 'true or false';
    case Date = 'a date';
    case DateTime = 'a moment';

    public static function of(SimpleField $field): self
    {
        return match (true) {
            $field instanceof IntegerField, $field instanceof DecimalField => self::Number,
            $field instanceof BooleanField => self::Boolean,
            $field instanceof DateField => self::Date,
            $field instanceof DateTimeField => self::DateTime,
            default => self::Text,
        };
    }

    public function isOrdered(): bool
    {
        return $this === self::Number || $this === self::Date || $this === self::DateTime;
    }
}
