<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Holds the token the pages read with, and asks for another one before it ends. */
final readonly class StoreAccess
{
    public const string PROFILE = 'register_reader';

    private const string KEY = 'store_access_token';

    /** So that no request leaves with a token that ends on its way. */
    private const int SECONDS_BEFORE_THE_END = 60;

    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
        private CacheInterface $cache,
    ) {}

    public function token(): string
    {
        return $this->cache->get(self::KEY, function (ItemInterface $item): string {
            $response = $this->http->request('POST', '/access-tokens', ['body' => json_encode(['profile' => self::PROFILE, 'actor' => 'contract-register'], \JSON_THROW_ON_ERROR)]);

            if ($response->getStatusCode() !== 201) {
                throw new StoreRefused('POST /access-tokens', $response->getStatusCode(), $response->getContent(false));
            }

            $issued = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($issued) && \is_string($issued['token'] ?? null) && \is_string($issued['ends_at'] ?? null));
            $item->expiresAt(new \DateTimeImmutable($issued['ends_at'])->modify(\sprintf('-%d seconds', self::SECONDS_BEFORE_THE_END)));

            return $issued['token'];
        });
    }

    public function newToken(): string
    {
        $this->cache->delete(self::KEY);

        return $this->token();
    }
}
