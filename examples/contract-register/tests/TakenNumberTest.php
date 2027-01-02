<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Form\TakenNumber;
use ContractRegister\Page\Lists;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoreReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TakenNumberTest extends TestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-000000000001';

    #[TestWith([200, '{"name": "Nowak", "first_name": "Anna"}', 'The contract with Anna Nowak has this number already.', self::ID])]
    #[TestWith([200, '"0195c1a2-7b3e-7f10-9c44-000000000002"', 'Another contract has this number already.', self::ID])]
    #[TestWith([404, 'null', 'Another contract has this number already.', null])]
    public function testAContractIsNamedOnlyAsFarAsItIsSeen(int $status, string $counterparty, string $message, ?string $shown): void
    {
        // GIVEN
        $contract = \sprintf('{"id": "%s", "revision": 1, "changed": {"at": "2027-01-01T00:00:00Z", "by": "test"}, "content": {"counterparty": %s}}', self::ID, $counterparty);
        $http = new MockHttpClient([
            new MockResponse('{"token": "t", "ends_at": "2099-01-01T00:00:00Z"}', ['http_code' => 201]),
            new MockResponse('{"version": "1.0", "definition": {"fields": [{"name": "name"}, {"name": "first_name"}]}}'),
            new MockResponse($contract, ['http_code' => $status]),
        ], 'http://store');
        $store = new StoreReader($http, new StoreAccess($http, new ArrayAdapter(), new ReadsAs()));

        // WHEN
        $named = new TakenNumber($store, new Lists($store, new ShownTypes($store)))->named([new Finding('/number', 'In the words of the store.', self::ID), new Finding('/unit', 'Left as it is.')]);

        // THEN
        self::assertEquals([new Finding('/number', $message, $shown), new Finding('/unit', 'Left as it is.')], $named);
    }
}
