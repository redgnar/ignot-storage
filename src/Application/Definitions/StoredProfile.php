<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;

final readonly class StoredProfile
{
    public function __construct(public ProfileName $name, public DefinitionJson $profile) {}
}
