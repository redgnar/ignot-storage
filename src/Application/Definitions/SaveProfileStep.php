<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;

final readonly class SaveProfileStep implements PlanStep
{
    /** @param ExpectedRevision $revision the one it replaces */
    public function __construct(public ProfileName $name, public ExpectedRevision $revision) {}
}
