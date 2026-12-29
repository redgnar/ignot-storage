<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use Ingot\Attribute\Constraints;
use Ingot\Attribute\Name as Key;

final class TextField extends Field
{
    public const int MAX_LENGTH = 1_000_000;

    /** An index entry has a size limit on every database, and a character takes up to four bytes. */
    public const int MAX_FILTERABLE_LENGTH = 255;

    #[Key('max_length')]
    #[Constraints(minimum: 1, maximum: self::MAX_LENGTH)]
    public private(set) int $maxLength = self::MAX_LENGTH;

    public function characters(): int
    {
        return $this->maxLength;
    }
}
