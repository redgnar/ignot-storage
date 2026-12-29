<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ChangeNumber;

final readonly class AuditPage
{
    /** @param ChangeNumber|null $next the cursor of the next page, null on the last one */
    public function __construct(public AuditEntries $entries, public ?ChangeNumber $next) {}
}
