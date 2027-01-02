<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\TypeDefinition;

final readonly class DefineTypeStep implements PlanStep
{
    /** @param bool $isTheFile whether the definition is the one of the file, and not a part of it */
    public function __construct(public TypeDefinition $definition, public bool $isTheFile) {}
}
