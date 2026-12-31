<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Page\RefusedByTheStore;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class RefusedByTheStoreTest extends TestCase
{
    #[TestWith(['GET', '2.0', 302])]
    #[TestWith(['GET', '1.1', 400])]
    #[TestWith(['POST', '2.0', 400])]
    public function testAPageIsAskedForAgainWhenATypeChangedInTheMiddleOfIt(string $method, string $versionNow, int $status): void
    {
        // GIVEN
        $definition = static fn(string $version): MockResponse => new MockResponse(json_encode(['version' => $version, 'definition' => ['fields' => []]], \JSON_THROW_ON_ERROR));
        $http = new MockHttpClient([new MockResponse('{"token": "t", "ends_at": "2099-01-01T00:00:00Z"}', ['http_code' => 201]), $definition('1.1'), $definition($versionNow)], 'http://store');
        $shown = new ShownTypes(new StoreReader(new RetryableHttpClient($http), new StoreAccess($http, new ArrayAdapter(), new ReadsAs())));
        $shown->of(ObjectType::Contract);
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), Request::create('/contracts?sort=number', $method), HttpKernelInterface::MAIN_REQUEST, new StoreRefused('GET /objects/contract', 400, '{}'));

        // WHEN
        new RefusedByTheStore(new Environment(new ArrayLoader(['refused.html.twig' => ''])), $shown)($event);

        // THEN
        self::assertSame($status, $event->getResponse()?->getStatusCode());
        self::assertSame($status === 302 ? '/contracts?sort=number' : null, $event->getResponse()->headers->get('Location'));
    }
}
