<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Types\Exception\ValueNotValid;

/** The revision a writer has seen. 0 stands for an object that does not exist yet. */
final readonly class ExpectedRevision
{
    public function __construct(public int $value)
    {
        if ($value < 0 || $value > RevisionNumber::MAX) {
            throw new ValueNotValid(\sprintf('The expected revision is between 0 and %d.', RevisionNumber::MAX));
        }
    }

    /**
     * @param RevisionNumber|null $actual null when there is no object
     *
     * @throws UnexpectedRevision
     */
    public function check(?RevisionNumber $actual): void
    {
        if ($this->value !== ($actual->value ?? 0)) {
            throw UnexpectedRevision::of($this, $actual);
        }
    }
}
