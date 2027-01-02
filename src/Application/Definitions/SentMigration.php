<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\TypeDefinition;

/** A file of what a type goes through: a migration, or the definition the next one starts from. */
final readonly class SentMigration
{
    /**
     * @param int $number its place among those of the type
     * @param TypeDefinition $definition what the type has afterwards, with the lookups of the file
     * @param MigrationRequest|null $request null when the definition is changed in place
     * @param bool $decidesLookups whether the file says itself which lookups there are
     */
    public function __construct(
        public DefinitionPath $path,
        public int $number,
        public TypeDefinition $definition,
        public ?MigrationRequest $request,
        public bool $decidesLookups,
    ) {}
}
