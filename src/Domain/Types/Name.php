<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\NameNotValid;
use Ingot\Attribute\Constraints;

abstract readonly class Name
{
    /** data_<type>_v<major>_<field> has to fit in the 63 bytes of a PostgreSQL identifier. */
    public const int MAX_LENGTH = 24;

    public const string PATTERN = '^[a-z][a-z0-9_]*$';

    final public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw NameNotValid::of($value);
        }

        if (static::isReserved($value)) {
            throw NameNotValid::reserved($value);
        }
    }

    public static function isReserved(string $value): bool
    {
        return false;
    }
}
