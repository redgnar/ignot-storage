<?php

declare(strict_types=1);

namespace App\Application\Definitions\Port;

use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;

/** A store that runs somewhere, seen from its management door. */
interface RemoteStore
{
    /**
     * @return \Generator<int, StoredType|StoredProfile> types by name, and then profiles by name
     *
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function definitions(): \Generator;

    /**
     * Changes nothing.
     *
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function plan(SentFiles $files): StorePlan;

    /**
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function define(TypeName $name, DefinitionJson $definition): void;

    /**
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function change(TypeName $name, DefinitionJson $definition, ExpectedVersion $expected): void;

    /**
     * @throws StoreHasChanged
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function save(ProfileName $name, DefinitionJson $profile, ExpectedRevision $expected): void;
}
