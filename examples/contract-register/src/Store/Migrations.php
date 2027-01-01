<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** The changes of types that write every object again. */
final readonly class Migrations
{
    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
    ) {}

    public function isOpen(ObjectType $type): bool
    {
        return $this->open($type->value) !== null;
    }

    /** @return string|null the id of the one that is neither over nor abandoned */
    public function open(string $type): ?string
    {
        foreach (self::answer($this->http->request('GET', self::path($type)), 200)->list('migrations') as $migration) {
            if (!Migration::read($migration)->isOver()) {
                return $migration->text('id');
            }
        }

        return null;
    }

    /** @param array<mixed> $migration */
    public function tried(string $type, array $migration): Trial
    {
        return Trial::read(self::answer($this->http->request('POST', self::path($type), ['body' => json_encode(['dry_run' => true] + $migration, \JSON_THROW_ON_ERROR), 'timeout' => 60]), 200));
    }

    /**
     * @param array<mixed> $migration
     *
     * @return string its id
     */
    public function start(string $type, array $migration): string
    {
        return self::answer($this->http->request('POST', self::path($type), ['body' => json_encode(['dry_run' => false] + $migration, \JSON_THROW_ON_ERROR)]), 202)->text('id');
    }

    public function one(string $type, string $id): Migration
    {
        return Migration::read(self::answer($this->http->request('GET', self::path($type) . '/' . $id), 200));
    }

    private static function path(string $type): string
    {
        return \sprintf('/types/%s/migrations', $type);
    }

    private static function answer(ResponseInterface $response, int $expected): Answer
    {
        return $response->getStatusCode() === $expected
            ? Answer::read(json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR))
            : throw new StoreRefused('/types/…/migrations', $response->getStatusCode(), $response->getContent(false));
    }
}
