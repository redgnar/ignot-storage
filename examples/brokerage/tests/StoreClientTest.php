<?php

declare(strict_types=1);

namespace Brokerage\Tests;

use Brokerage\Store\Batch;
use Brokerage\Store\Caller;
use Brokerage\Store\Created;
use Brokerage\Store\NewObject;
use Brokerage\Store\ObjectId;
use Brokerage\Store\ObjectType;
use Brokerage\Store\StoreClient;
use Brokerage\Store\StoreRefused;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StoreClientTest extends TestCase
{
    public function testAnObjectWhoseOwnerWasDeletedSinceIsLeftOut(): void
    {
        // GIVEN
        $store = self::store(422, '{"errors": [{"pointer": "/customer", "code": "object.no_such_target"}]}');

        // WHEN
        $created = $store->create(self::batch(), new Caller('test'));

        // THEN
        self::assertEquals(new Created(0, 1), $created);
    }

    #[TestWith([422, '{"errors": [{"code": "object.no_such_target"}, {"code": "object.unknown_field"}]}'])]
    #[TestWith([422, '{"errors": []}'])]
    #[TestWith([500, ''])]
    public function testAnyOtherRefusalStopsTheWriting(int $status, string $answer): void
    {
        // GIVEN
        $store = self::store($status, $answer);

        // THEN
        $this->expectExceptionObject(new StoreRefused('PUT /objects/broker/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', $status, $answer));

        // WHEN
        $store->create(self::batch(), new Caller('test'));
    }

    private static function store(int $status, string $answer): StoreClient
    {
        return new StoreClient(new MockHttpClient(new MockResponse($answer, ['http_code' => $status]), 'http://store'));
    }

    private static function batch(): Batch
    {
        return new Batch(new NewObject(ObjectType::Broker, new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), []));
    }
}
