<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\AffectedProfiles;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeVersion;

final readonly class ChangeTypeStep implements PlanStep
{
    /**
     * @param TypeVersion $version the one it is changed from
     * @param Differences $differences none when the definition is the same, and its tables are not what it says
     * @param AffectedProfiles $profiles as they are now, those that are saved afterwards included
     * @param bool $isTheFile whether the definition is the one of the file
     * @param DefinitionPath|null $with the file, when it is not that of the type
     */
    public function __construct(
        public TypeDefinition $definition,
        public TypeVersion $version,
        public Differences $differences,
        public AffectedProfiles $profiles,
        public bool $isTheFile,
        public ?DefinitionPath $with = null,
    ) {}
}
