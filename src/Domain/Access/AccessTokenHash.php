<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

/** The SHA-256 of the text of a token, in hexadecimal. The text cannot be found from it. */
final readonly class AccessTokenHash
{
    public function __construct(public string $value)
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            throw new ValueNotValid('A SHA-256 is written with 64 hexadecimal digits in lowercase.');
        }
    }
}
