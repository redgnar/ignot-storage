<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\RevisionNumber;

/** A kept revision without its content. */
final readonly class RevisionSummary
{
    public function __construct(public RevisionNumber $number, public Authorship $authorship, public ?RevisionNumber $restoredFrom) {}
}
