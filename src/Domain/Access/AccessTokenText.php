<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** Whoever has it has the access, so it belongs in no message, no log and no table. */
final readonly class AccessTokenText
{
    private const int BYTES = 32;

    public function __construct(#[\SensitiveParameter] public string $value)
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $value) !== 1) {
            throw new ValueNotValid('An access token has 43 characters: letters, digits, "-" and "_".');
        }
    }

    public static function random(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '='));
    }

    public function hash(): AccessTokenHash
    {
        return new AccessTokenHash(hash('sha256', $this->value));
    }
}
