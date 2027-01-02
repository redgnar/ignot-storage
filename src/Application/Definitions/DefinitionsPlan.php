<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Types\TypeNames;

/** What would be done so that a store has what the files say. */
final readonly class DefinitionsPlan
{
    /**
     * @param PlanSteps $steps in their order, and none when there are findings
     * @param TypeNames $keptLookups types that keep those of the store, because their files say nothing of any
     * @param TypeNames $lostLookups types of which some cannot be kept, because they do not go with the fields any more
     * @param TypeNames $onlyTypes what the store has and no file is about
     * @param ProfileNames $onlyProfiles the same for profiles
     */
    public function __construct(
        public PlanSteps $steps,
        public TypeNames $keptLookups,
        public TypeNames $lostLookups,
        public TypeNames $onlyTypes,
        public ProfileNames $onlyProfiles,
        public DefinitionFindings $findings,
    ) {}
}
