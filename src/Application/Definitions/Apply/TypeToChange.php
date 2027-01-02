<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\ProfileNames;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;

final readonly class TypeToChange implements StepToDo
{
    /**
     * @param ExpectedVersion $expected the version the plan was made for
     * @param ProfileNames $profiles those that will open nothing of the type, or show more of it
     */
    public function __construct(
        public TypeName $name,
        public ExpectedVersion $expected,
        public DifferenceTexts $differences,
        public ProfileNames $profiles,
        private DefinitionJson $definition,
    ) {}

    public function doIn(RemoteStore $store): \Generator
    {
        yield from [];
        $store->change($this->name, $this->definition, $this->expected);
    }
}
