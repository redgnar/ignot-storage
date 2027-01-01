<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Exception\ValueNotValid;

/** An object as it was sent. */
final readonly class ObjectDocument
{
    public const int MAX_BYTES = ObjectContent::MAX_BYTES;

    public function __construct(public string $json)
    {
        if (\strlen($json) > self::MAX_BYTES) {
            throw new ValueNotValid(\sprintf('An object has at most %d bytes.', self::MAX_BYTES));
        }
    }
}
