<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Port\RemoteStore;
use App\Domain\Types\TypeName;

final readonly class TypeToDefine implements StepToDo
{
    public function __construct(public TypeName $name, private DefinitionJson $definition) {}

    public function doIn(RemoteStore $store): \Generator
    {
        yield from [];
        $store->define($this->name, $this->definition);
    }
}
