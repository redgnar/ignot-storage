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

    /** Which fields can be asked for. */
    public function shown(ObjectType $type): ShownType
    {
        $path = '/types/' . $type->value;
        $response = $this->ask([$path], [])[0];

        return $response->getStatusCode() === 404 ? ShownType::none() : ShownType::read(self::json($response, $path));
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

    /**
     * One request for each, side by side, because a filter cannot name ids.
     *
     * @param array<string> $ids
     *
     * @return array<string, StoredObject> by their ids, without those that are gone
     */
    public function some(ObjectType $type, array $ids, string $select): array
    {
        $paths = $objects = [];

        foreach (array_unique($ids) as $id) {
            if (ObjectId::isValid($id)) {
                $paths[$id] = \sprintf('/objects/%s/%s', $type->value, $id);
            }
        }

        // Every status is read before any is judged: a refusal nobody has read throws an exception of its own.
        $there = array_filter($this->ask($paths, ['select' => $select]), static fn(ResponseInterface $response): bool => !\in_array($response->getStatusCode(), [404, 410], true));

        foreach ($there as $id => $response) {
            $objects[$id] = StoredObject::read(self::json($response, $type->value));
        }

        return $objects;
    }

    public function revision(ObjectType $type, string $id, int $revision): StoredRevision
    {
        $answer = Answer::read($this->get(\sprintf('/objects/%s/%s/revisions/%d', $type->value, $id, $revision)));

        return new StoredRevision($answer->number('revision'), $answer->change('changed'), $answer->numberOrNull('restored_from'), $answer->content(), $answer->isTrue('has_migrated'));
    }

    /** The revisions and the audit are two lists of the store, each with a cursor of its own. 0 is the beginning. */
    public function history(ObjectType $type, string $id, int $beforeRevision = 0, int $beforeChange = 0, int $limit = 20): HistoryPage
    {
        $path = \sprintf('/objects/%s/%s', $type->value, $id);
        $audit = Answer::read($this->get($path . '/audit', ['limit' => (string) $limit] + ($beforeChange > 0 ? ['cursor' => (string) $beforeChange] : [])));
        $revisions = Answer::read($this->get($path . '/revisions', ['limit' => (string) $limit] + ($beforeRevision > 0 ? ['cursor' => (string) $beforeRevision] : [])));
        $audited = $entries = [];

        foreach ($audit->list('entries') as $entry) {
            $audited[$entry->number('revision')] = $entry;
        }

        foreach ($revisions->list('revisions') as $one) {
            $entry = $audited[$one->number('revision')] ?? null;
            $entries[] = new HistoryEntry(
                $one->number('revision'),
                $one->change('changed'),
                $entry?->text('operation') ?? '',
                $entry?->texts('fields') ?? [],
                $one->numberOrNull('restored_from'),
                $one->isTrue('has_content'),
            );
        }

        return new HistoryPage($entries, $revisions->numberOrNull('next'), $audit->numberOrNull('next'));
    }

    /** @return list<Referrers> those with somebody in them */
    public function referrers(ObjectType $type, string $id): array
    {
        $referrers = array_map(
            static fn(Answer $one): Referrers => new Referrers(ObjectType::from($one->text('type')), $one->text('field'), $one->text('on_delete'), $one->texts('ids')),
            Answer::read($this->get(\sprintf('/objects/%s/%s/referrers', $type->value, $id)))->list('referrers'),
        );

        return array_values(array_filter($referrers, static fn(Referrers $one): bool => $one->ids !== []));
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): mixed
    {
        return self::json($this->ask([$path], $query)[0], $path);
    }

    private static function json(ResponseInterface $response, string $path): mixed
    {
        if ($response->getStatusCode() !== 200) {
            throw new StoreRefused('GET ' . $path, $response->getStatusCode(), $response->getContent(false));
        }

        return json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Side by side, and those the store refuses for their token once more with another one.
     *
     * @template K of array-key
     *
     * @param array<K, string> $paths
     * @param array<string, string> $query
     *
     * @return array<K, ResponseInterface>
     */
    private function ask(array $paths, array $query): array
    {
        $responses = $this->send($paths, $query, $this->access->token());
        $refused = array_filter($responses, static fn(ResponseInterface $response): bool => $response->getStatusCode() === 401);

        return $refused === [] ? $responses : array_replace($responses, $this->send(array_intersect_key($paths, $refused), $query, $this->access->newToken()));
    }

    /**
     * @template K of array-key
     *
     * @param array<K, string> $paths
     * @param array<string, string> $query
     *
     * @return array<K, ResponseInterface>
     */
    private function send(array $paths, array $query, string $token): array
    {
        return array_map(fn(string $path): ResponseInterface => $this->http->request('GET', $path, ['query' => $query, 'auth_bearer' => $token, 'max_retries' => 0]), $paths);
    }
}
