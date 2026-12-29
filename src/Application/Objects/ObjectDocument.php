<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\Exception\ValueNotValid;

/** An object as it was sent. */
final readonly class ObjectDocument
{
    /** One text of the highest length fits, and twice as much fits in one packet of MariaDB: quotes are escaped. */
    public const int MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(public string $json)
    {
        if (\strlen($json) > self::MAX_BYTES) {
            throw new ValueNotValid(\sprintf('An object has at most %d bytes.', self::MAX_BYTES));
        }
    }
}
