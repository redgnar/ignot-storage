<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Around the client of the pages. Counts the requests that write several objects together, and breaks one of them off. */
final class FailingWrites implements HttpClientInterface
{
    use DecoratorTrait;

    public static int $writes = 0;

    /** @var int which one, 0 for none */
    public static int $failing = 0;

    /** What happens before each of them is sent. */
    public static ?\Closure $meanwhile = null;

    public static bool $isStoreAway = false;

    /** @param array<mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ($url === '/writes') {
            ++self::$writes;
            (self::$meanwhile ?? static fn(): null => null)();
        }

        if (self::$isStoreAway) {
            return new MockHttpClient(new MockResponse('', ['error' => 'Nobody listens.']), 'http://store')->request($method, $url);
        }

        return $url === '/writes' && self::$writes === self::$failing
            ? new MockHttpClient(new MockResponse('', ['http_code' => 500]), 'http://store')->request($method, $url)
            : $this->client->request($method, $url, $options);
    }
}
