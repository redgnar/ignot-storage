<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Exception\ValueNotValid;

/** What the file is called where it came from. It is only shown, and never part of a path. */
final readonly class FileName
{
    public const int MAX_LENGTH = 255;

    public function __construct(public string $value)
    {
        if (preg_match(\sprintf('~^[^\p{Cc}/\\\\]{1,%d}$~Du', self::MAX_LENGTH), $value) !== 1) {
            throw new ValueNotValid(\sprintf('The name of a file has 1 to %d characters, without slashes and control characters.', self::MAX_LENGTH));
        }
    }
}
