<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\RevisionNumber;

final readonly class WriteOutcome
{
    /**
     * @param bool $created whether the object is new
     * @param RevisionNumber $revision the one the object is at after the write
     */
    public function __construct(public bool $created, public RevisionNumber $revision) {}
}
