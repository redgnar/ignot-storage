<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Holds a token for each reader, and asks for another one before it ends. */
final readonly class StoreAccess
{
    /** So that no request leaves with a token that ends on its way. */
    private const int SECONDS_BEFORE_THE_END = 60;

    public function __construct(
        #[Target('store.client')]
        private HttpClientInterface $http,
        private CacheInterface $cache,
        private WhoReads $who,
    ) {}

    public function token(): string
    {
        $reading = $this->who->current();

        return $this->cache->get(self::key($reading), function (ItemInterface $item) use ($reading): string {
            [$token, $end] = $this->issue($reading, $reading->profile === ReadingProfile::UnitStaff ? ['unit' => $this->unitOf($reading->employee)] : []);
            $item->expiresAt($end->modify(\sprintf('-%d seconds', self::SECONDS_BEFORE_THE_END)));

            return $token;
        });
    }

    public function newToken(): string
    {
        $this->cache->delete(self::key($this->who->current()));

        return $this->token();
    }

    private static function key(Reading $reading): string
    {
        return \sprintf('store_access_token.%s.%s', $reading->profile->value, $reading->employee);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array{string, \DateTimeImmutable} the token and its end
     */
    private function issue(Reading $reading, array $values): array
    {
        $request = ['profile' => $reading->profile->value, 'actor' => $reading->actor()] + ($values === [] ? [] : ['values' => $values]);
        $issued = Answer::read(self::answer($this->http->request('POST', '/access-tokens', ['body' => json_encode($request, \JSON_THROW_ON_ERROR)]), 201, 'POST /access-tokens'));

        return [$issued->text('token'), new \DateTimeImmutable($issued->text('ends_at'))];
    }

    /** Never taken from the browser: it decides what is seen. */
    private function unitOf(string $employee): string
    {
        [$token] = $this->issue(new Reading(ReadingProfile::Everything), []);
        $path = '/objects/employee/' . $employee;

        return StoredObject::read(self::answer($this->http->request('GET', $path, ['query' => ['select' => 'unit'], 'auth_bearer' => $token]), 200, $path))->text('unit');
    }

    private static function answer(ResponseInterface $response, int $expected, string $request): mixed
    {
        return $response->getStatusCode() === $expected
            ? json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR)
            : throw new StoreRefused($request, $response->getStatusCode(), $response->getContent(false));
    }
}
