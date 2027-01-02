<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\StoreAddress;
use Symfony\Component\HttpClient\CurlHttpClient;

final readonly class HttpRemoteStores implements RemoteStores
{
    /** @param string $key nothing for a store that asks for none */
    public function __construct(#[\SensitiveParameter] private string $key) {}

    public function at(StoreAddress $address): RemoteStore
    {
        return new HttpRemoteStore(new CurlHttpClient(), $address, $this->key);
    }
}
