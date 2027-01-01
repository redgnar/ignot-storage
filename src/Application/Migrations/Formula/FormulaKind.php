<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\TextField;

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
            $field instanceof TextField, $field instanceof ChoiceField, $field instanceof ReferenceField, $field instanceof ExternalAddressField, $field instanceof FileField => self::Text,
            default => throw new \LogicException(\sprintf('Nobody has said what a field of class %s is in a formula.', $field::class)),
        };
    }

    public function isOrdered(): bool
    {
        return $this === self::Number || $this === self::Date || $this === self::DateTime;
    }
}
