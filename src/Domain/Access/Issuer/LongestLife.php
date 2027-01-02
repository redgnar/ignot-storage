<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** How long a signed token may be valid, in seconds. Short, because nothing ends a single one early. */
#[Transparent]
final readonly class LongestLife
{
    public const int USUAL = 900;
    public const int MAX = 3600;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $seconds = self::USUAL,
    ) {
        if ($seconds < 1 || $seconds > self::MAX) {
            throw new ValueNotValid(\sprintf('A signed token is valid for 1 to %d seconds.', self::MAX));
        }
    }
}
