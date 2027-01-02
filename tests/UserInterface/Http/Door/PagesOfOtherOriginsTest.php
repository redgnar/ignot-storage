<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Door;

use App\Tests\MigratesDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class PagesOfOtherOriginsTest extends WebTestCase
{
    use MigratesDatabase;

    private const string PAGE = 'https://register.example.org';

    private const string SETTING = 'https://partner.example.net,' . self::PAGE;

    /** @var array<mixed> */
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        parent::tearDown();
    }

    #[TestWith(['GET', '/health', 200])]
    #[TestWith(['GET', '/types', 401])]
    #[TestWith(['GET', '/types/', 301])]
    #[TestWith(['GET', '/nowhere', 404])]
    #[TestWith(['POST', '/types', 404])]
    public function testEveryAnswerNamesTheOneOriginThatAsked(string $method, string $path, int $status): void
    {
        // WHEN
        $response = self::ask('public', self::SETTING, $method, $path, self::PAGE);

        // THEN
        self::assertSame($status, $response->getStatusCode());
        self::assertSame(['access-control-allow-origin' => [self::PAGE], 'access-control-expose-headers' => ['Content-Disposition, ETag, Retry-After']], self::said($response));
        self::assertContains('Origin', $response->getVary());
    }

    #[TestWith(['/types'])]
    #[TestWith(['/nowhere'])]
    public function testABrowserIsToldWhatAPageMaySend(string $path): void
    {
        // WHEN
        $response = self::ask('public', self::SETTING, 'OPTIONS', $path, self::PAGE, true);

        // THEN
        self::assertSame([204, ''], [$response->getStatusCode(), $response->getContent()]);
        self::assertEquals([
            'access-control-allow-origin' => [self::PAGE],
            'access-control-allow-methods' => ['GET, HEAD'],
            'access-control-allow-headers' => ['Authorization, If-None-Match'],
            'access-control-expose-headers' => ['Content-Disposition, ETag, Retry-After'],
            'access-control-max-age' => ['600'],
        ], self::said($response));
    }

    #[TestWith(['public', self::SETTING, 'https://other.example'])]
    #[TestWith(['public', self::SETTING, 'null'])]
    #[TestWith(['public', self::SETTING, null])]
    #[TestWith(['public', '', self::PAGE])]
    #[TestWith(['management', self::SETTING, self::PAGE])]
    public function testNobodyElseIsToldAnything(string $door, string $setting, ?string $origin): void
    {
        foreach (['GET', 'OPTIONS'] as $method) {
            // WHEN
            $response = self::ask($door, $setting, $method, '/types', $origin, true);

            // THEN
            self::assertSame([], self::said($response));
            self::assertNotSame(204, $response->getStatusCode());
            self::assertSame($door === 'public' && $setting !== '', \in_array('Origin', $response->getVary(), true));
        }
    }

    public function testASettingThatCannotBeUsedOpensNothing(): void
    {
        // WHEN
        $response = self::ask('public', '*', 'GET', '/health', self::PAGE);

        // THEN
        self::assertSame([500, []], [$response->getStatusCode(), self::said($response)]);
    }

    private static function ask(string $door, string $setting, string $method, string $path, ?string $origin, bool $before = false): Response
    {
        $_ENV = ['DOOR' => $door, 'ALLOWED_ORIGINS' => $setting] + $_ENV;
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->disableReboot();
        self::migrate();
        $client->request($method, $path, server: ($origin === null ? [] : ['HTTP_ORIGIN' => $origin]) + ($before ? ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization'] : []));

        return $client->getResponse();
    }

    /** @return array<string, list<string|null>> what it says to a page of another origin */
    private static function said(Response $response): array
    {
        return array_filter($response->headers->all(), static fn(string $name): bool => str_starts_with($name, 'access-control-'), \ARRAY_FILTER_USE_KEY);
    }
}
