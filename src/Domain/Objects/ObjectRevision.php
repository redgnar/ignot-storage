<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/** An object as it was after one of its changes. */
final readonly class ObjectRevision
{
    /** @param ObjectContent|null $content null when the change was a deletion, or the object was erased */
    public function __construct(
        public RevisionNumber $number,
        public ?ObjectContent $content,
        public Authorship $authorship,
        public ?RevisionNumber $restoredFrom = null,
    ) {}
}
