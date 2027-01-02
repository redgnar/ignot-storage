<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Domain\Objects\RevisionNumber;

final readonly class SavedIssuer
{
    /** @param RevisionNumber $revision the one the issuer is at after it */
    public function __construct(public bool $isNew, public RevisionNumber $revision) {}
}
