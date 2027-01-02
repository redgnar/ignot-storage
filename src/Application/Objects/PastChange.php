<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\RevisionNumber;

/** What a deletion did to one object, and what became of the object since. */
final readonly class PastChange
{
    /**
     * @param RevisionNumber $now the revision the object is at
     * @param int|null $bytes of the content it had before, null when that is not kept
     */
    public function __construct(
        public DeletionChange $change,
        public RevisionNumber $now,
        public bool $isGone,
        public bool $isErased,
        public ?int $bytes,
    ) {}

    public function isUntouched(): bool
    {
        return !$this->isErased && $this->now->value === $this->change->revision->value;
    }

    public function before(): RevisionNumber
    {
        return new RevisionNumber($this->change->revision->value - 1);
    }
}
