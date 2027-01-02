<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Exception\ValueNotValid;

/** Whoever has it has the access, so it belongs in no message, no log and no table. */
final readonly class SignedTokenText
{
    public const int MAX_BYTES = 8192;

    public function __construct(#[\SensitiveParameter] public string $value)
    {
        if (self::isTooLong($value) || preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $value) !== 1) {
            throw new ValueNotValid(\sprintf('A signed token has three parts with a dot between them, and at most %d bytes.', self::MAX_BYTES));
        }
    }

    /** No token of the store has a dot, so neither kind is ever tried as the other. */
    public static function isMeant(#[\SensitiveParameter] string $sent): bool
    {
        return str_contains($sent, '.');
    }

    public static function isTooLong(#[\SensitiveParameter] string $sent): bool
    {
        return \strlen($sent) > self::MAX_BYTES;
    }
}
