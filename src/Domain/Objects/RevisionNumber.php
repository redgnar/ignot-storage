<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class RevisionNumber
{
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new ValueNotValid('The number of a revision is at least 1.');
        }
    }

    public function next(): self
    {
        return new self($this->value + 1);
    }
}
