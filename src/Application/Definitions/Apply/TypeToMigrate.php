<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\Exception\MigrationDoesNotPass;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\ProfileNames;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;

final readonly class TypeToMigrate implements StepToDo
{
    /**
     * @param ExpectedVersion $expected the version the plan was made for
     * @param DefinitionPath|null $with null when the definition alone says everything
     * @param ProfileNames $profiles those that will open nothing of the type, or show more of it
     * @param ProfileNames $ofDirectory those that fit the type again when everything is done
     * @param bool $canBeTried whether that is possible before the other steps
     */
    public function __construct(
        public TypeName $name,
        public ExpectedVersion $expected,
        public ?DefinitionPath $with,
        public DifferenceTexts $differences,
        public ProfileNames $profiles,
        private ProfileNames $ofDirectory,
        public bool $canBeTried,
        private DefinitionJson $request,
    ) {}

    public function tryIn(RemoteStore $store): TriedMigration
    {
        return $store->tryMigration($this->name, $this->request, $this->expected)->closingOnly($this->ofDirectory);
    }

    public function doIn(RemoteStore $store): \Generator
    {
        yield $tried = $this->tryIn($store);

        if (!$tried->passes()) {
            throw MigrationDoesNotPass::of($this->name);
        }

        yield from new MigrationToWaitFor($this->name, $store->migrate($this->name, $this->request, $this->expected))->doIn($store);
    }
}
