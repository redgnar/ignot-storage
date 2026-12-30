<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/** An object as it was after one of its changes. */
final readonly class ObjectRevision
{
    public function __construct(
        public RevisionNumber $number,
        public ObjectContent $content,
        public Authorship $authorship,
        public ?RevisionNumber $restoredFrom = null,
    ) {}
}
