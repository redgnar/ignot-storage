<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\DateValue;
use App\Domain\Types\Value\SimpleValue;

/** The changes of kind there are, and what each makes of a value. */
final class KindCast
{
    /** @var array<class-string<Field>, list<class-string<Field>>> */
    public const array KINDS = [
        TextField::class => [IntegerField::class, DecimalField::class, DateField::class, DateTimeField::class, BooleanField::class, ChoiceField::class],
        IntegerField::class => [TextField::class, DecimalField::class],
        DecimalField::class => [TextField::class, IntegerField::class],
        DateField::class => [TextField::class, DateTimeField::class],
        DateTimeField::class => [TextField::class, DateField::class],
        BooleanField::class => [TextField::class],
        ChoiceField::class => [TextField::class],
    ];

    public static function isPossible(Field $from, Field $to): bool
    {
        if ($from instanceof ListField) {
            return $to instanceof ListField && self::isPossible($from->of, $to->of);
        }

        // One value becomes a list of one, and is not changed otherwise.
        if ($to instanceof ListField) {
            return $from instanceof SimpleField && $from::class === $to->of::class && self::targetOf($from) === self::targetOf($to->of);
        }

        return \in_array($to::class, self::KINDS[$from::class] ?? [], true);
    }

    /** @return string|int|float|bool as it would be sent for the new field; a value that cannot become one is left as it is */
    public static function convert(SimpleValue $value, Field $to): string|int|float|bool
    {
        // A decimal number is written with every digit of its scale.
        $written = \is_bool($value->value) ? ($value->value ? 'true' : 'false') : (string) $value->value;

        return match (true) {
            $to instanceof TextField => $written,
            $to instanceof IntegerField => WrittenNumber::whole($written) ?? $value->toJson(),
            $to instanceof DecimalField => WrittenNumber::decimal($written) ?? $value->toJson(),
            $to instanceof BooleanField => ['true' => true, 'false' => false][$written] ?? $value->toJson(),
            $to instanceof DateTimeField && $value instanceof DateValue => $written . 'T00:00:00Z',
            $to instanceof DateField && $value instanceof DateTimeValue => substr($written, 0, 10),
            default => $value->toJson(),
        };
    }

    private static function targetOf(Field $field): ?string
    {
        return $field instanceof ReferenceField ? $field->to->value : null;
    }
}
