<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Port\RemoteStore;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;

final readonly class ProfileToSave implements StepToDo
{
    /** @param ExpectedRevision $expected the revision the plan was made for */
    public function __construct(public ProfileName $name, public ExpectedRevision $expected, private DefinitionJson $profile) {}

    public function doIn(RemoteStore $store): \Generator
    {
        yield from [];
        $store->save($this->name, $this->profile, $this->expected);
    }
}
