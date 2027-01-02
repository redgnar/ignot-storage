<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Objects\RevisionNumber;

final readonly class SavedProfile
{
    /** @param RevisionNumber $revision the one the profile is at after it */
    public function __construct(public bool $isNew, public RevisionNumber $revision) {}
}
