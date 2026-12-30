<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** In bytes. */
#[Transparent]
final readonly class FileMaxSize
{
    public const int MAX = 64 * 1024 * 1024;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $value = self::MAX,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('The size of a file is limited to 1 to %d bytes.', self::MAX));
        }
    }
}
