<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;

/** A type as the directory wants it, beside what the store has. */
final readonly class WantedType
{
    /**
     * @param TypeDefinition $definition as the file has it
     * @param bool $decidesLookups whether the file says itself which lookups there are
     * @param Type|null $current null when the store has none, or nobody finished it
     * @param SentMigrations|null $migrations null when one of them cannot be read
     */
    public function __construct(
        public DefinitionPath $file,
        public TypeDefinition $definition,
        public bool $decidesLookups,
        public ?Type $current,
        public ?SentMigrations $migrations,
    ) {}
}
