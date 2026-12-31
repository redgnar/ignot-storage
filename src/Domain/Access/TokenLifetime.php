<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** How long a token is valid, in seconds. */
#[Transparent]
final readonly class TokenLifetime
{
    public const int USUAL = 900;
    public const int MAX = 86_400;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $seconds,
    ) {
        if ($seconds < 1 || $seconds > self::MAX) {
            throw new ValueNotValid(\sprintf('A token is valid for 1 to %d seconds.', self::MAX));
        }
    }
}
