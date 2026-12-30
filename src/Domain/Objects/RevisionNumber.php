<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class RevisionNumber
{
    /** What the column of a revision can hold. */
    public const int MAX = 2_147_483_647;

    public function __construct(public int $value)
    {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('The number of a revision is between 1 and %d.', self::MAX));
        }
    }

    public function next(): self
    {
        return new self($this->value + 1);
    }
}
