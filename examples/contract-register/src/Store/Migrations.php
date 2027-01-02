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

    /** Whether there is one that is neither over nor abandoned. */
    public function isOpen(ObjectType $type): bool
    {
        $answer = self::answer($this->http->request('GET', \sprintf('/types/%s/migrations', $type->value)));

        return array_any($answer->list('migrations'), static fn(Answer $one): bool => !\in_array($one->text('state'), ['switched', 'abandoned'], true));
    }

    private static function answer(ResponseInterface $response): Answer
    {
        return $response->getStatusCode() === 200
            ? Answer::read(json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR))
            : throw new StoreRefused('/types/…/migrations', $response->getStatusCode(), $response->getContent(false));
    }
}
