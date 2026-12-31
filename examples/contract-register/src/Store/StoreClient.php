<?php

declare(strict_types=1);

namespace ContractRegister\Store;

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
        $new = 0;
        $withoutTarget = [];

        foreach ($this->putAll($batch, $caller) as $number => [$status, $answer]) {
            $object = $batch->at($number);
            $places = self::places('object.no_such_target', $status, $answer);

            if ($places !== []) {
                $withoutTarget[] = $object->without(...$places);
            } else {
                $new += self::isNew($object, $status, $answer) ? 1 : 0;
            }
        }

        $again = new Batch(...$withoutTarget);

        foreach ($this->putAll($again, $caller) as $number => [$status, $answer]) {
            // The reference is required: what the object belongs to was deleted.
            if (self::places('object.required', $status, $answer) === []) {
                $new += self::isNew($again->at($number), $status, $answer) ? 1 : 0;
            }
        }

        return new Created($new, \count($batch) - $new);
    }

    private static function isNew(NewObject $object, int $status, string $answer): bool
    {
        return match ($status) {
            201 => true,
            204, 410, 412 => false,
            default => throw new StoreRefused('PUT ' . self::path($object), $status, $answer),
        };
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

    /** @return list<string> the pointers of a refusal with nothing but this code, otherwise none */
    private static function places(string $code, int $status, string $answer): array
    {
        $problem = $status === 422 ? json_decode($answer, true) : null;
        $errors = \is_array($problem) ? $problem['errors'] ?? null : null;
        $pointers = [];

        foreach (\is_array($errors) ? $errors : [] as $error) {
            if (!\is_array($error) || ($error['code'] ?? null) !== $code || !\is_string($error['pointer'] ?? null)) {
                return [];
            }

            $pointers[] = $error['pointer'];
        }

        return $pointers;
    }
}
