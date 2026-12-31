<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Store\Batch;
use ContractRegister\Store\Caller;
use ContractRegister\Store\Created;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreClient;
use ContractRegister\Store\StoreRefused;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StoreClientTest extends TestCase
{
    public function testAnObjectWhoseOwnerWasDeletedSinceIsLeftOut(): void
    {
        // GIVEN
        $store = self::store(
            new MockResponse('{"errors": [{"pointer": "/counterparty", "code": "object.no_such_target"}]}', ['http_code' => 422]),
            new MockResponse('{"errors": [{"pointer": "/counterparty", "code": "object.required"}]}', ['http_code' => 422]),
        );

        // WHEN
        $created = $store->create(self::batch(), new Caller('test'));

        // THEN
        self::assertEquals(new Created(0, 1), $created);
    }

    public function testAnObjectIsWrittenWithoutTheReferencesItCanDoWithout(): void
    {
        // GIVEN
        $refusal = '{"errors": [{"pointer": "/contact", "code": "object.no_such_target"}, {"pointer": "/relations/1/other", "code": "object.no_such_target"}]}';
        $second = new MockResponse('', ['http_code' => 201]);
        $store = self::store(new MockResponse($refusal, ['http_code' => 422]), $second);
        $relations = [['other' => 'a', 'kind' => 'owner'], ['other' => 'b', 'kind' => 'guarantor']];

        // WHEN
        $created = $store->create(self::batch(['contact' => 'c', 'relations' => $relations]), new Caller('test'));

        // THEN
        self::assertEquals(new Created(1, 0), $created);
        self::assertSame(
            '{"contact":null,"relations":[{"other":"a","kind":"owner"},{"other":null,"kind":"guarantor"}]}',
            $second->getRequestOptions()['body'],
        );
    }

    #[TestWith([422, '{"errors": [{"pointer": "/a", "code": "object.no_such_target"}, {"pointer": "/b", "code": "object.unknown_field"}]}'])]
    #[TestWith([422, '{"errors": []}'])]
    #[TestWith([500, ''])]
    public function testAnyOtherRefusalStopsTheWriting(int $status, string $answer): void
    {
        // GIVEN
        $store = self::store(...array_fill(0, 2, new MockResponse($answer, ['http_code' => $status])));

        // THEN
        $this->expectExceptionObject(new StoreRefused('PUT /objects/unit/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', $status, $answer));

        // WHEN
        $store->create(new Batch(...self::batch(), ...self::batch()), new Caller('test'));
    }

    #[TestWith([422, '{"errors": [{"pointer": "/b", "code": "object.unknown_field"}]}'])]
    #[TestWith([500, ''])]
    public function testARefusalOfTheSecondTryStopsTheWritingToo(int $status, string $answer): void
    {
        // GIVEN
        $store = self::store(
            new MockResponse('{"errors": [{"pointer": "/contact", "code": "object.no_such_target"}]}', ['http_code' => 422]),
            new MockResponse($answer, ['http_code' => $status]),
        );

        // THEN
        $this->expectExceptionObject(new StoreRefused('PUT /objects/unit/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', $status, $answer));

        // WHEN
        $store->create(self::batch(), new Caller('test'));
    }

    public function testATypeThatDiffersOnlyInItsLookupsGetsThem(): void
    {
        // GIVEN
        $put = new MockResponse('', ['http_code' => 204]);
        $store = self::store(new MockResponse('', ['http_code' => 409]), $put, new MockResponse('', ['http_code' => 201]));

        // WHEN
        $store->define('{"name": "contract", "lookups": [{"equal": ["a", "b"]}]}');

        // THEN
        self::assertSame(['PUT', 'http://store/types/contract/lookups', '{"lookups":[{"equal":["a","b"]}]}'], [$put->getRequestMethod(), $put->getRequestUrl(), $put->getRequestOptions()['body']]);
    }

    #[TestWith([422, 'PUT /types/contract/lookups', 422])]
    #[TestWith([204, 'POST /types', 409])]
    public function testATypeThatDiffersInMoreIsRefused(int $answerToThePut, string $request, int $status): void
    {
        // GIVEN
        $store = self::store(new MockResponse('', ['http_code' => 409]), new MockResponse('', ['http_code' => $answerToThePut]), new MockResponse('', ['http_code' => 409]));

        // THEN
        $this->expectExceptionObject(new StoreRefused($request, $status, ''));

        // WHEN
        $store->define('{"name": "contract"}');
    }

    private static function store(MockResponse ...$answers): StoreClient
    {
        return new StoreClient(new MockHttpClient($answers, 'http://store'));
    }

    /** @param array<string, mixed> $content */
    private static function batch(array $content = []): Batch
    {
        return new Batch(new NewObject(ObjectType::Unit, new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $content));
    }
}
