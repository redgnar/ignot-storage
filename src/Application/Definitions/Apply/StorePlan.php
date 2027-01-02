<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\ProfileNames;
use App\Application\Types\TypeNames;

/** What a store answers about a directory. */
final readonly class StorePlan
{
    /** @param DefinitionFindings $findings with any of them there are no steps */
    public function __construct(
        public StepsToDo $steps,
        public TypeNames $keptLookups,
        public TypeNames $lostLookups,
        public TypeNames $onlyTypes,
        public ProfileNames $onlyProfiles,
        public DefinitionFindings $findings,
    ) {}

    public function withFindings(DefinitionFindings $findings): self
    {
        return new self($this->steps, $this->keptLookups, $this->lostLookups, $this->onlyTypes, $this->onlyProfiles, $findings);
    }
}
