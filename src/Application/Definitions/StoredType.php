<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;

final readonly class StoredType
{
    public function __construct(public TypeName $name, public TypeVersion $version, public DefinitionJson $definition) {}
}
