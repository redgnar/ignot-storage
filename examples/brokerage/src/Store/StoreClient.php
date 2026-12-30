<?php

declare(strict_types=1);

namespace Brokerage\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class StoreClient
{
    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
    ) {}

    /** Can be repeated with the same definition. */
    public function define(string $definition): void
    {
        $response = $this->http->request('POST', '/types', ['body' => $definition]);

        if ($response->getStatusCode() !== 201) {
            throw self::refusal('POST /types', $response);
        }
    }

    /** Never changes an object that is already there. */
    public function create(Batch $batch, Caller $caller): Created
    {
        $responses = [];

        foreach ($batch as $object) {
            $path = \sprintf('/objects/%s/%s', $object->type->value, $object->id->value);
            $responses[$path] = $this->http->request('PUT', $path, [
                'headers' => ['Caller-Identity' => $caller->identity, 'Expected-Revision' => '0'],
                'body' => json_encode($object->content, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ]);
        }

        $new = 0;

        foreach ($responses as $path => $response) {
            $status = $response->getStatusCode();

            if ($status === 201) {
                ++$new;
            } elseif (!\in_array($status, [204, 410, 412], true) && !($status === 422 && self::pointsAtNothing($response))) {
                throw self::refusal('PUT ' . $path, $response);
            }
        }

        return new Created($new, \count($batch) - $new);
    }

    /** What the object belongs to was deleted since. */
    private static function pointsAtNothing(ResponseInterface $response): bool
    {
        $errors = $response->toArray(false)['errors'] ?? null;

        return \is_array($errors) && $errors !== []
            && array_all($errors, static fn(mixed $error): bool => \is_array($error) && ($error['code'] ?? null) === 'object.no_such_target');
    }

    private static function refusal(string $request, ResponseInterface $response): StoreRefused
    {
        return new StoreRefused($request, $response->getStatusCode(), $response->getContent(false));
    }
}
