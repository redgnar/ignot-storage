<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class StoreReader
{
    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
        private StoreAccess $access,
    ) {}

    public function one(ObjectType $type, string $id, string $select): StoredObject
    {
        return StoredObject::read($this->get(\sprintf('/objects/%s/%s', $type->value, $id), ['select' => $select]));
    }

    public function page(ObjectType $type, string $select, Filter $filter = new Filter(), string $sort = 'id', string $cursor = '', int $limit = 50): ObjectPage
    {
        $query = ['select' => $select, 'filter' => $filter->toString(), 'sort' => $sort, 'cursor' => $cursor, 'limit' => (string) $limit];
        $answer = $this->get('/objects/' . $type->value, array_filter($query, static fn(string $value): bool => $value !== ''));

        if (!\is_array($answer) || !\is_array($answer['objects'] ?? null) || !\array_key_exists('next', $answer)) {
            throw new \UnexpectedValueException('The store answered with something that is no list.');
        }

        return new ObjectPage(array_map(StoredObject::read(...), array_values($answer['objects'])), \is_string($answer['next']) ? $answer['next'] : null);
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query): mixed
    {
        $response = $this->ask($path, $query, $this->access->token());

        // It was withdrawn, or the store was set up anew.
        if ($response->getStatusCode() === 401) {
            $response = $this->ask($path, $query, $this->access->newToken());
        }

        if ($response->getStatusCode() !== 200) {
            throw new StoreRefused('GET ' . $path, $response->getStatusCode(), $response->getContent(false));
        }

        return json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $query */
    private function ask(string $path, array $query, string $token): ResponseInterface
    {
        return $this->http->request('GET', $path, ['query' => $query, 'auth_bearer' => $token, 'max_retries' => 0]);
    }
}
