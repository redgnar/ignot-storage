<?php

declare(strict_types=1);

namespace App\Domain\Types;

use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class TypeName extends Name
{
    /** data_a_v1_b_v1_c would be both field c of type a_v1_b and field b_v1_c of type a. */
    public const string VERSION_PATTERN = '_v\d+(_|$)';

    public static function isReserved(string $value): bool
    {
        return preg_match('/' . self::VERSION_PATTERN . '/', $value) === 1;
    }
}
