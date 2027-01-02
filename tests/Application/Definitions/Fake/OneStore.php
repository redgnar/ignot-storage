<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Fake;

use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;

final readonly class OneStore implements RemoteStore, RemoteStores
{
    /** @var list<StoredType|StoredProfile> */
    private array $definitions;

    public function __construct(StoredType|StoredProfile ...$definitions)
    {
        $this->definitions = array_values($definitions);
    }

    public function at(StoreAddress $address): RemoteStore
    {
        return $this;
    }

    public function definitions(): \Generator
    {
        yield from $this->definitions;
    }

    public function plan(SentFiles $files): StorePlan
    {
        throw new \LogicException('Nobody asked for a plan.');
    }

    public function define(TypeName $name, DefinitionJson $definition): void
    {
        throw new \LogicException('Nobody asked for a change.');
    }

    public function change(TypeName $name, DefinitionJson $definition, ExpectedVersion $expected): void
    {
        throw new \LogicException('Nobody asked for a change.');
    }

    public function save(ProfileName $name, DefinitionJson $profile, ExpectedRevision $expected): void
    {
        throw new \LogicException('Nobody asked for a change.');
    }
}
