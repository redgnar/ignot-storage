<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HttpRemoteStore implements RemoteStore
{
    public function __construct(private HttpClientInterface $http, private StoreAddress $address, #[\SensitiveParameter] private string $key) {}

    public function definitions(): \Generator
    {
        $cursor = '';

        do {
            $answer = $this->ask('GET', '/definitions?limit=' . PageSize::MAX . ($cursor === '' ? '' : '&cursor=' . rawurlencode($cursor)));

            try {
                foreach ($answer->lists('types') as $type) {
                    yield new StoredType(new TypeName($type->text('name')), TypeVersion::parse($type->text('version')), new DefinitionJson($type->json('definition')));
                }

                foreach ($answer->lists('profiles') as $profile) {
                    yield new StoredProfile(new ProfileName($profile->text('name')), new RevisionNumber($profile->number('revision')), new DefinitionJson($profile->json('profile')));
                }
            } catch (NameNotValid|ValueNotValid) {
                throw StoreRefused::another(200, 'GET /definitions');
            }

            $cursor = $answer->textOrNull('next');
        } while ($cursor !== null);
    }

    /**
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    private function ask(string $method, string $uri): RemoteAnswer
    {
        try {
            // Followed, a redirect would take the key along to another place.
            $response = $this->http->request($method, $this->address->value . $uri, ['max_redirects' => 0, 'headers' => $this->key === '' ? [] : ['Application-Key' => $this->key]]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $failure) {
            throw StoreNotReached::at($this->address, $failure);
        }

        $request = $method . ' ' . explode('?', $uri)[0];

        if ($status >= 300) {
            throw RemoteAnswer::refusal($status, $request, $body);
        }

        return RemoteAnswer::of($status, $request, $body);
    }
}
