<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use Ingot\Error\MappingError;

final readonly class DefinitionFinding
{
    public function __construct(public DefinitionPath $file, public MappingError $error) {}
}
