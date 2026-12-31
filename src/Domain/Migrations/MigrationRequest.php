<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\TypeDefinition;

/** What somebody wants a type to become, and how its objects get there. */
final readonly class MigrationRequest
{
    public function __construct(public TypeDefinition $definition, public Steps $steps, public bool $dryRun = false) {}
}
