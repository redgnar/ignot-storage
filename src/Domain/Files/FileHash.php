<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Exception\ValueNotValid;

/** The SHA-256 of the bytes, in hexadecimal. */
final readonly class FileHash
{
    public const int LENGTH = 64;

    public function __construct(public string $value)
    {
        if (preg_match(\sprintf('/^[0-9a-f]{%d}$/D', self::LENGTH), $value) !== 1) {
            throw new ValueNotValid(\sprintf('A SHA-256 is written with %d hexadecimal digits in lowercase.', self::LENGTH));
        }
    }
}
