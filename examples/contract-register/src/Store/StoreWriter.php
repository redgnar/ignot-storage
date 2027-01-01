<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Writes of a person who waits for them. Each says which revision it was decided on, and can be sent twice. */
final readonly class StoreWriter
{
    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
    ) {}

    /**
     * @param array<string, mixed> $content the whole of it
     * @param int $expected 0 for a new object
     */
    public function save(ObjectType $type, ObjectId $id, array $content, int $expected, Caller $caller): void
    {
        $this->send('PUT', \sprintf('/objects/%s/%s', $type->value, $id->value), $expected, $caller, json_encode((object) $content, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function restore(ObjectType $type, ObjectId $id, int $revision, int $expected, Caller $caller): void
    {
        $this->send('POST', \sprintf('/objects/%s/%s/revisions/%d/restore', $type->value, $id->value, $revision), $expected, $caller);
    }

    public function delete(ObjectType $type, ObjectId $id, int $expected, Caller $caller): void
    {
        $this->send('DELETE', \sprintf('/objects/%s/%s', $type->value, $id->value), $expected, $caller);
    }

    public function erase(ObjectType $type, ObjectId $id, int $expected, Caller $caller): void
    {
        $this->send('DELETE', \sprintf('/objects/%s/%s?erase=true', $type->value, $id->value), $expected, $caller);
    }

    private function send(string $method, string $path, int $expected, Caller $caller, string $body = ''): void
    {
        $response = $this->http->request($method, $path, [
            'headers' => ['Caller-Identity' => $caller->identity, 'Expected-Revision' => (string) $expected],
            'body' => $body,
            'max_retries' => 1,
        ]);

        if (!\in_array($response->getStatusCode(), [201, 204], true)) {
            throw new StoreRefused($method . ' ' . $path, $response->getStatusCode(), $response->getContent(false));
        }
    }
}
