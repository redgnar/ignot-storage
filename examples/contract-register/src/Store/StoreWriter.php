<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Writes of a person who waits for them. Each says which revision it was decided on, and can be sent twice. */
final readonly class StoreWriter
{
    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
        private Migrations $migrations,
    ) {}

    /**
     * @param array<string, mixed> $content the whole of it
     * @param int $expected 0 for a new object
     */
    public function save(ObjectType $type, ObjectId $id, array $content, int $expected, Caller $caller): void
    {
        $this->send([$type], 'PUT', \sprintf('/objects/%s/%s', $type->value, $id->value), $caller, self::json((object) $content), $expected);
    }

    /** @param bool $together with what the same deletion took along or cleared */
    public function restore(ObjectType $type, ObjectId $id, int $revision, bool $together, int $expected, Caller $caller): Restored
    {
        $path = \sprintf('/objects/%s/%s/revisions/%d/restore%s', $type->value, $id->value, $revision, $together ? '?with=deleted' : '');
        $response = $this->send([$type], 'POST', $path, $caller, expected: $expected);

        return new Restored((int) $response->getHeaders()['object-revision'][0], array_map(
            static fn(Answer $one): LeftOut => new LeftOut(
                $one->textOrNull('type') === null ? null : ObjectType::from($one->text('type')),
                $one->textOrNull('type') === null ? [] : $one->texts('ids'),
                $one->text('code'),
            ),
            Answer::read(json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR))->list('not_restored'),
        ));
    }

    /** All of them, or none. */
    public function saveTogether(Caller $caller, Decided ...$objects): void
    {
        $writes = array_map(static fn(Decided $one): array => ['put' => [
            'type' => $one->object->type->value,
            'id' => $one->object->id->value,
            'content' => (object) $one->object->content,
            'expected_revision' => $one->revision,
        ]], array_values($objects));
        $types = array_values(array_unique(array_map(static fn(Decided $one): ObjectType => $one->object->type, $objects), \SORT_REGULAR));
        $this->send($types, 'POST', '/writes', $caller, self::json(['writes' => $writes]));
    }

    public function delete(ObjectType $type, ObjectId $id, int $expected, Caller $caller): void
    {
        $this->send([$type], 'DELETE', \sprintf('/objects/%s/%s', $type->value, $id->value), $caller, expected: $expected);
    }

    public function erase(ObjectType $type, ObjectId $id, int $expected, Caller $caller): void
    {
        $this->send([$type], 'DELETE', \sprintf('/objects/%s/%s?erase=true', $type->value, $id->value), $caller, expected: $expected);
    }

    /** @param list<ObjectType> $types those of what is written */
    private function send(array $types, string $method, string $path, Caller $caller, string $body = '', ?int $expected = null): ResponseInterface
    {
        $response = $this->http->request($method, $path, [
            'headers' => ['Caller-Identity' => $caller->identity] + ($expected === null ? [] : ['Expected-Revision' => (string) $expected]),
            'body' => $body,
            'max_retries' => 1,
        ]);

        if (\in_array($response->getStatusCode(), [200, 201, 204], true)) {
            return $response;
        }

        $refusal = new StoreRefused($method . ' ' . $path, $response->getStatusCode(), $response->getContent(false));
        $changing = $refusal->status === 409 && ($refusal->findings() === [] || $refusal->has('object.type_is_migrating')) ? array_find($types, $this->migrations->isOpen(...)) : null;

        throw $changing === null ? $refusal : new BeingChanged($changing);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
