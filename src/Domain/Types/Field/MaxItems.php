<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class MaxItems
{
    public const int MAX = 1000;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $value = self::MAX,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('The number of entries of a list is from 1 to %d.', self::MAX));
        }
    }

    /** @throws ValueNotValid */
    public function check(int $entries): void
    {
        if ($entries > $this->value) {
            throw new ValueNotValid(\sprintf('The list has at most %d entries.', $this->value));
        }
    }
}
