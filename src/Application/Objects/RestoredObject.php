<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\RevisionNumber;

final readonly class RestoredObject
{
    /**
     * @param RevisionNumber $revision the one the object is at
     * @param LeftObjects $left what its last deletion did, and nobody has undone
     */
    public function __construct(public RevisionNumber $revision, public LeftObjects $left) {}
}
