<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StoreReaderTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    public function testATokenIsUsedUntilShortlyBeforeItsEnd(): void
    {
        // GIVEN
        $store = $this->store(self::token('a', 50), self::page(), self::token('b', 300), self::page(), self::page());

        // WHEN
        foreach (range(1, 3) as $ignored) {
            $store->page(ObjectType::Unit, 'name');
        }

        // THEN
        self::assertSame(['POST', 'GET Bearer a', 'POST', 'GET Bearer b', 'GET Bearer b'], $this->asked);
    }

    public function testATokenTheStoreDoesNotTakeAnyMoreIsReplacedOnce(): void
    {
        // GIVEN
        $refusal = new MockResponse('{}', ['http_code' => 401]);
        $store = $this->store(self::token('a'), $refusal, self::token('b'), self::page(), $refusal, self::token('c'), $refusal);

        // WHEN
        $store->page(ObjectType::Unit, 'name');

        try {
            $store->page(ObjectType::Unit, 'name');
            self::fail('The page was read.');
        } catch (StoreRefused $refused) {
            // THEN
            self::assertSame(401, $refused->status);
        }

        self::assertSame(['POST', 'GET Bearer a', 'POST', 'GET Bearer b', 'GET Bearer b', 'POST', 'GET Bearer c'], $this->asked);
    }

    public function testOfManyOnlyTheRefusedAreAskedForAgainWithOneNewToken(): void
    {
        // GIVEN
        $ids = array_map(static fn(int $number): string => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b1' . $number, range(1, 3));
        $refusal = new MockResponse('{}', ['http_code' => 401]);
        $store = $this->store(self::token('a'), self::unit($ids[0]), $refusal, $refusal, self::token('b'), self::unit($ids[1]), new MockResponse('{}', ['http_code' => 404]));

        // WHEN
        $units = $store->some(ObjectType::Unit, $ids, 'name');

        // THEN
        self::assertSame([$ids[0], $ids[1]], array_keys($units));
        self::assertSame($ids[1], $units[$ids[1]]->id);
        self::assertSame(['POST', 'GET Bearer a', 'GET Bearer a', 'GET Bearer a', 'POST', 'GET Bearer b', 'GET Bearer b'], $this->asked);
    }

    public function testWithoutItsProfileNothingIsRead(): void
    {
        // THEN
        $this->expectExceptionObject(new StoreRefused('POST /access-tokens', 422, '{}'));

        // WHEN
        $this->store(new MockResponse('{}', ['http_code' => 422]))->page(ObjectType::Unit, 'name');
    }

    private function store(MockResponse ...$answers): StoreReader
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            /** @var array<string, list<string>> $headers */
            $headers = $options['normalized_headers'];
            $this->asked[] = trim($method . ' ' . substr($headers['authorization'][0] ?? '', \strlen('Authorization: ')));

            return array_shift($answers) ?? self::fail('There is no answer left.');
        }, 'http://store');

        return new StoreReader($http, new StoreAccess($http, new ArrayAdapter()));
    }

    private static function token(string $token, int $seconds = 900): MockResponse
    {
        return new MockResponse(\sprintf('{"token": "%s", "ends_at": "%s"}', $token, new \DateTimeImmutable(\sprintf('+%d seconds', $seconds))->format(\DATE_ATOM)), ['http_code' => 201]);
    }

    private static function unit(string $id): MockResponse
    {
        return new MockResponse(\sprintf('{"id": "%s", "revision": 1, "changed": {"at": "2026-12-31T00:00:00Z", "by": "a"}, "content": {"name": "a"}}', $id));
    }

    private static function page(): MockResponse
    {
        return new MockResponse('{"objects": [], "next": null}');
    }
}
