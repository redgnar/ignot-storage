<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Exception\ValueNotValid;

/** In bytes. */
final readonly class FileSize
{
    public function __construct(public int $value)
    {
        if ($value < 0) {
            throw new ValueNotValid('The size of a file is not negative.');
        }
    }
}
