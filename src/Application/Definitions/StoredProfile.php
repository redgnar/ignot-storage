<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;
use App\Domain\Objects\RevisionNumber;

final readonly class StoredProfile
{
    public function __construct(public ProfileName $name, public RevisionNumber $revision, public DefinitionJson $profile) {}
}
