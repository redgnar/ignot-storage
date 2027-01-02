<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Types\TypeNames;

final readonly class ExportReport
{
    /**
     * @param DefinitionPaths $written files that are new, or say something else now
     * @param int $same how many stay as they are
     * @param DefinitionPaths $unknown files of types and profiles the store does not have
     * @param TypeNames $withoutLookups types whose lookups are in no file
     * @param TypeNames $ownLookups types whose file keeps lookups the store does not have
     * @param TypeNames $lostLookups types whose file had lookups that do not go with their fields any more
     * @param TypeNames $migrating types with a migration that is not over, and in no file
     */
    public function __construct(
        public DefinitionPaths $written,
        public int $same,
        public DefinitionPaths $unknown,
        public TypeNames $withoutLookups,
        public TypeNames $ownLookups,
        public TypeNames $lostLookups,
        public TypeNames $migrating,
    ) {}
}
