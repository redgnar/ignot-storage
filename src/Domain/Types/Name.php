<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\NameNotValid;

/** The name of a type or a field. It becomes part of SQL identifiers, so nothing else may. */
final readonly class Name
{
    /** Leaves room for data_<type>_v<major>_<field> in the 63 bytes PostgreSQL keeps. */
    public const int MAX_LENGTH = 24;

    public function __construct(public string $value)
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw NameNotValid::of($value);
        }
    }
}
