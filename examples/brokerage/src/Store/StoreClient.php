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
            throw new StoreRefused('POST /types', $response->getStatusCode(), $response->getContent(false));
        }
    }

    /** Never changes an object that is already there. */
    public function create(Batch $batch, Caller $caller): Created
    {
        $answers = $this->putAll($batch, $caller);
        $new = 0;
        $withoutTarget = [];

        foreach ($batch as $number => $object) {
            [$status, $answer] = $answers[$number];

            if ($status === 201) {
                ++$new;
            } elseif ($status === 422 && ($places = self::missingTargets($answer)) !== []) {
                $withoutTarget[] = $object->without(...$places);
            } elseif (!\in_array($status, [204, 410, 412], true)) {
                throw new StoreRefused('PUT ' . self::path($object), $status, $answer);
            }
        }

        if ($withoutTarget !== []) {
            // Refused again where the reference is required: what the object belongs to was deleted.
            $statuses = array_column($this->putAll(new Batch(...$withoutTarget), $caller), 0);
            $new += \count(array_keys($statuses, 201, true));
        }

        return new Created($new, \count($batch) - $new);
    }

    /** @return array<int, array{int, string}> the status and the body of every answer */
    private function putAll(Batch $batch, Caller $caller): array
    {
        $responses = [];

        foreach ($batch as $number => $object) {
            $responses[$number] = $this->http->request('PUT', self::path($object), [
                'headers' => ['Caller-Identity' => $caller->identity, 'Expected-Revision' => '0'],
                'body' => json_encode($object->content, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ]);
        }

        // All are read before any is judged: a refusal nobody has read throws an exception of its own.
        return array_map(static fn(ResponseInterface $response): array => [$response->getStatusCode(), $response->getContent(false)], $responses);
    }

    private static function path(NewObject $object): string
    {
        return \sprintf('/objects/%s/%s', $object->type->value, $object->id->value);
    }

    /** @return list<string> the pointers, and none when anything else is wrong too */
    private static function missingTargets(string $answer): array
    {
        $problem = json_decode($answer, true);
        $errors = \is_array($problem) ? $problem['errors'] ?? null : null;
        $pointers = [];

        foreach (\is_array($errors) ? $errors : [] as $error) {
            if (!\is_array($error) || ($error['code'] ?? null) !== 'object.no_such_target' || !\is_string($error['pointer'] ?? null)) {
                return [];
            }

            $pointers[] = $error['pointer'];
        }

        return $pointers;
    }
}
