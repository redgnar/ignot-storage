<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\RevisionNumber;

final readonly class RevisionPage
{
    /** @param RevisionNumber|null $next the cursor of the next page, null on the last one */
    public function __construct(public RevisionSummaries $revisions, public ?RevisionNumber $next) {}
}
