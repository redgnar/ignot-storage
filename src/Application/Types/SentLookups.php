<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\Exception\ValueNotValid;

/** The lookups of a type as they were sent. */
final readonly class SentLookups
{
    public const int MAX_BYTES = 64 * 1024;

    public function __construct(public string $json)
    {
        if (\strlen($json) > self::MAX_BYTES) {
            throw new ValueNotValid(\sprintf('The lookups of a type have at most %d bytes.', self::MAX_BYTES));
        }
    }
}
