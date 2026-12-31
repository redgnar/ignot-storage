<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Exception\ValueNotValid;

/** What all the computed values of one object may cost together, however many entries its lists have. */
final class ComputingCost
{
    /** Ten times the largest object. */
    public const int MAX_BYTES = 40_000_000;

    private int $left = self::MAX_BYTES;

    /** @throws ValueNotValid */
    public function take(int $bytes): void
    {
        if (($this->left -= $bytes) < 0) {
            throw new ValueNotValid(\sprintf('Computing the values of this object goes through more than %d bytes.', self::MAX_BYTES));
        }
    }
}
