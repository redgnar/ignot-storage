<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\AffectedProfiles;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\TypeVersion;

final readonly class MigrateTypeStep implements PlanStep
{
    /**
     * @param MigrationRequest $request with the lookups the type is to keep
     * @param TypeVersion $version the one it starts from
     * @param AffectedProfiles $profiles as they are now, those that are saved afterwards included
     * @param DefinitionPath|null $with null when the definition alone says everything
     * @param bool $isTheFile whether the request is the one of the file
     * @param bool $canBeTried whether the store has everything now that a dry run needs
     */
    public function __construct(
        public MigrationRequest $request,
        public TypeVersion $version,
        public Differences $differences,
        public AffectedProfiles $profiles,
        public ?DefinitionPath $with,
        public bool $isTheFile,
        public bool $canBeTried = false,
    ) {}

    public function thatCanBeTried(): self
    {
        return new self($this->request, $this->version, $this->differences, $this->profiles, $this->with, $this->isTheFile, true);
    }
}
