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

    /** Can be repeated with the same definition, or with one that differs only in its lookups. */
    public function define(string $definition): void
    {
        if ($this->isDefinedAs($definition)) {
            return;
        }

        $type = json_decode($definition, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($type) && \is_string($type['name'] ?? null));
        $path = \sprintf('/types/%s/lookups', $type['name']);
        // A type with many objects gets an index first, which takes a while.
        $response = $this->http->request('PUT', $path, ['body' => json_encode(['lookups' => $type['lookups'] ?? []], \JSON_THROW_ON_ERROR), 'timeout' => 600]);

        if ($response->getStatusCode() !== 204) {
            throw new StoreRefused('PUT ' . $path, $response->getStatusCode(), $response->getContent(false));
        }

        $this->post($definition, [201]);
    }

    /** Whether a type is there with exactly this definition. One that is not there at all is defined. */
    public function isDefinedAs(string $definition): bool
    {
        return $this->post($definition, [201, 409]) === 201;
    }

    /**
     * Without writing any object again: a change that needs that is refused.
     *
     * @return list<string> the profiles that would need to be looked at
     */
    public function change(string $name, string $definition): array
    {
        // A type with many objects gets an index first, which takes a while.
        $response = $this->http->request('PUT', '/types/' . $name, ['body' => $definition, 'timeout' => 600]);

        return match ($response->getStatusCode()) {
            204 => [],
            200 => array_map(static fn(Answer $one): string => $one->text('name'), Answer::read(json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR))->list('profiles')),
            default => throw new StoreRefused('PUT /types/' . $name, $response->getStatusCode(), $response->getContent(false)),
        };
    }

    /** Replaces the one that is there. */
    public function saveProfile(string $name, string $profile): void
    {
        $response = $this->http->request('PUT', '/profiles/' . $name, ['body' => $profile]);

        if (!\in_array($response->getStatusCode(), [201, 204], true)) {
            throw new StoreRefused('PUT /profiles/' . $name, $response->getStatusCode(), $response->getContent(false));
        }
    }

    /** @param list<int> $expected */
    private function post(string $definition, array $expected): int
    {
        $response = $this->http->request('POST', '/types', ['body' => $definition]);

        return \in_array($response->getStatusCode(), $expected, true)
            ? $response->getStatusCode()
            : throw new StoreRefused('POST /types', $response->getStatusCode(), $response->getContent(false));
    }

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
