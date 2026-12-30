<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;

/** Counts the changes of all objects of a type, in the order of their commits. */
final readonly class ChangeNumber
{
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new ValueNotValid('The number of a change is at least 1.');
        }
    }
}
