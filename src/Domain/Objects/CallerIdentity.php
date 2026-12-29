<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;

/** Who asked, in the words of whoever called: the store does not check it. */
final readonly class CallerIdentity
{
    public const int MAX_LENGTH = 200;

    public function __construct(public string $value)
    {
        if (preg_match('/^[!-~]([ -~]*[!-~])?$/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('The identity of a caller has 1 to %d printable ASCII characters.', self::MAX_LENGTH));
        }
    }
}
