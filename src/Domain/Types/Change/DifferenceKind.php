<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

enum DifferenceKind
{
    case Field;
    case RequiredField;
    case Removal;
    case Kind;
    case Required;
    case Optional;
    case WiderLimit;
    case NarrowerLimit;
    /** The precision or the scale of a decimal number. */
    case Digits;
    case Filterable;
    case Searchable;
    case Target;
    case OnDelete;
    case Description;
    case Classification;
    /** Of fields, options or media types that stay the same. */
    case Order;
    /** Whether the type is versioned, audited or erasable. */
    case Option;
    case Lookups;
    /** Which fields no two objects have the same values in. */
    case Unique;

    /** Whether what is stored has to be written again, or may not fit any more. */
    public function needsMigration(): bool
    {
        return match ($this) {
            self::RequiredField, self::Removal, self::Kind, self::Required, self::NarrowerLimit, self::Digits, self::Target, self::OnDelete, self::Option => true,
            self::Field, self::Optional, self::WiderLimit, self::Filterable, self::Searchable, self::Description, self::Classification, self::Order, self::Lookups, self::Unique => false,
        };
    }

    /** Whether the definition says something else about an object afterwards, and not only how fast it is found. */
    public function makesAVersion(): bool
    {
        return $this !== self::Lookups;
    }
}
