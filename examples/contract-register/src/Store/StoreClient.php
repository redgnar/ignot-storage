<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class StoreClient
{
    /** So that the store, which takes 1000, can write some of them side by side. */
    private const int TOGETHER = 500;

    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
    ) {}

    /** Never changes an object that is already there. */
    public function create(Batch $batch, Caller $caller): Filled
    {
        $filled = new Filled();

        foreach ($this->writeTogether($batch->parts(self::TOGETHER), $caller) as [$part, $isWritten]) {
            $filled = $filled->plus($isWritten ? new Filled(\count($part)) : $this->writeOneByOne($part, $caller));
        }

        return $filled;
    }

    /**
     * Side by side.
     *
     * @param list<Batch> $parts
     *
     * @return list<array{Batch, bool}> whether all of each part is there now, or nothing was written
     */
    private function writeTogether(array $parts, Caller $caller): array
    {
        $responses = array_map(fn(Batch $part): ResponseInterface => $this->http->request('POST', '/writes', [
            'headers' => ['Caller-Identity' => $caller->identity],
            'body' => json_encode(['writes' => array_map(static fn(NewObject $one): array => ['put' => [
                'type' => $one->type->value, 'id' => $one->id->value, 'content' => (object) $one->content, 'expected_revision' => 0,
            ]], iterator_to_array($part))], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
        ]), $parts);
        // All are read before any is judged: a refusal nobody has read throws an exception of its own.
        $answers = array_map(static fn(ResponseInterface $response): array => [$response->getStatusCode(), $response->getContent(false)], $responses);

        return array_map(static fn(Batch $part, array $answer): array => [$part, match ($answer[0]) {
            200 => true,
            409, 422 => false,
            default => throw new StoreRefused('POST /writes', $answer[0], $answer[1]),
        }], $parts, $answers);
    }

    /** What is already there, or has lost what it points at, keeps its whole part from being written together. */
    private function writeOneByOne(Batch $batch, Caller $caller): Filled
    {
        $there = 0;
        $withoutTarget = [];

        foreach ($this->putAll($batch, $caller) as $number => [$status, $answer]) {
            $object = $batch->at($number);
            $places = self::places('object.no_such_target', $status, $answer);

            if ($places !== []) {
                $withoutTarget[] = $object->without(...$places);
            } else {
                $there += self::isThere($object, $status, $answer) ? 1 : 0;
            }
        }

        $again = new Batch(...$withoutTarget);

        foreach ($this->putAll($again, $caller) as $number => [$status, $answer]) {
            // The reference is required: what the object belongs to was deleted.
            if (self::places('object.required', $status, $answer) === []) {
                $there += self::isThere($again->at($number), $status, $answer) ? 1 : 0;
            }
        }

        return new Filled($there, \count($batch) - $there);
    }

    private static function isThere(NewObject $object, int $status, string $answer): bool
    {
        return match ($status) {
            201, 204 => true,
            410, 412 => false,
            // Somebody gave its number to a contract of their own.
            409 => self::places('object.value_taken', $status, $answer) !== [] ? false : throw new StoreRefused('PUT ' . self::path($object), $status, $answer),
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
        $problem = \in_array($status, [409, 422], true) ? json_decode($answer, true) : null;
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
