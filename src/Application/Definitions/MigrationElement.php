<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Migrations\Steps;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;

/** One thing a type went through: a migration, or a definition it had right before one. */
final readonly class MigrationElement
{
    /** Two that lead to the same definition have the same, whatever its lookups are. */
    public string $key;

    public function __construct(TypeDefinition $definition, public ?Steps $steps, public DefinitionJson $json)
    {
        $this->key = self::keyOf($definition);
    }

    public static function inFile(SentMigration $file, DefinitionJson $json): self
    {
        return new self($file->definition, $file->request?->steps, $json);
    }

    public static function keyOf(TypeDefinition $definition): string
    {
        return hash('xxh128', var_export($definition->withLookups(new Lookups()), true));
    }

    /** Of a definition alone it says nothing whether a migration led to it. */
    public function isIn(self $file): bool
    {
        return $this->key === $file->key && ($this->steps === null || $file->steps !== null);
    }

    public function hasTheStepsOf(self $file): bool
    {
        return $this->steps === null || var_export($this->steps, true) === var_export($file->steps, true);
    }
}
