<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Fake;

use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;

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
}
