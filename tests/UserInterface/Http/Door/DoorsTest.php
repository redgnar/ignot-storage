<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Door;

use App\Tests\MigratesDatabase;
use App\UserInterface\Http\Door\Door;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Routing\RouterInterface;

final class DoorsTest extends WebTestCase
{
    use MigratesDatabase;

    private const string CLOSED = 'There is nothing at this address.';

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

    public function testEveryRouteSaysWhichDoorItBelongsTo(): void
    {
        // GIVEN
        $client = self::at(['DOOR' => 'public']);
        $public = [];

        foreach (self::routes() as [$name, $method, $path, $door]) {
            // WHEN
            $closed = self::isClosed(self::ask($client, $method, $path));

            // THEN
            self::assertNotNull(Door::tryFrom(\is_string($door) ? $door : ''), \sprintf('The route "%s" does not say which door it belongs to.', $name));
            self::assertSame($door !== 'public', $closed, $name);

            if (!$closed) {
                self::assertSame('GET', $method, $name);
                self::assertMatchesRegularExpression('~^/(objects|files|types|health)(/|$)~', $path);
                $public[] = $name;
            }
        }

        self::assertNotEmpty($public);
    }

    public function testTheManagementDoorAnswersEverything(): void
    {
        // GIVEN
        $client = self::at([]);

        foreach (self::routes() as [$name, $method, $path]) {
            // THEN
            self::assertFalse(self::isClosed(self::ask($client, $method, $path)), $name);
        }
    }

    #[TestWith(['HEAD', '/types', 401])]
    #[TestWith(['HEAD', '/health', 200])]
    #[TestWith(['GET', '/types/', 301])]
    #[TestWith(['GET', '/types/order', 401])]
    public function testThePublicDoorReads(string $method, string $path, int $status): void
    {
        // WHEN
        $response = self::ask(self::at(['DOOR' => 'public']), $method, $path);

        // THEN
        self::assertSame($status, $response->getStatusCode());
        self::assertFalse(self::isClosed($response));
    }

    #[TestWith(['HEAD', '/profiles'])]
    #[TestWith(['GET', '/profiles/'])]
    #[TestWith(['GET', '/access-tokens'])]
    #[TestWith(['POST', '/health'])]
    #[TestWith(['DELETE', '/types/order'])]
    #[TestWith(['OPTIONS', '/types'])]
    #[TestWith(['GET', '/nowhere'])]
    public function testWhatIsNotReadAtThePublicDoorIsNotThere(string $method, string $path): void
    {
        // GIVEN
        $client = self::at(['DOOR' => 'public']);

        // WHEN
        $response = self::ask($client, $method, $path);

        // THEN
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertNull($response->headers->get('Allow'));

        if ($method !== 'HEAD') {
            self::assertSame(self::ask($client, 'GET', '/nowhere/else')->getContent(), $response->getContent());
        }
    }

    public function testADoorNobodyChoseIsThePublicOne(): void
    {
        self::assertTrue(self::isClosed(self::ask(self::at(['DOOR' => '']), 'GET', '/profiles')));
    }

    public function testThePublicDoorNeedsNoSettingForCallers(): void
    {
        self::assertSame(401, self::ask(self::at(['DOOR' => 'public', 'TRUSTED_CALLERS' => '']), 'GET', '/types')->getStatusCode());
    }

    #[TestWith(['both'])]
    #[TestWith(['Public'])]
    public function testADoorThatDoesNotExistIsRefused(string $door): void
    {
        // THEN
        $this->expectExceptionObject(new \InvalidArgumentException('DOOR is "public" or "management".'));

        // WHEN
        Door::fromSetting($door);
    }

    #[TestWith([['TRUSTED_CALLERS' => '']])]
    #[TestWith([['TRUSTED_CALLERS' => 'key']])]
    public function testASettingThatCannotBeUsedOpensNothing(mixed $settings): void
    {
        // GIVEN
        self::assertIsArray($settings);

        // THEN
        self::assertSame(500, self::ask(self::at($settings), 'GET', '/types')->getStatusCode());
    }

    #[TestWith(['GET', '/types', null, 401])]
    #[TestWith(['GET', '/types', '', 401])]
    #[TestWith(['GET', '/types', 'wrong', 401])]
    #[TestWith(['GET', '/nowhere', 'wrong', 401])]
    #[TestWith(['POST', '/types', 'wrong', 401])]
    #[TestWith(['GET', '/profiles', 'right', 200])]
    #[TestWith(['GET', '/health', null, 200])]
    public function testAnApplicationShowsItsKey(string $method, string $path, ?string $key, int $status): void
    {
        // GIVEN
        $client = self::at(['TRUSTED_CALLERS' => 'key', 'APPLICATION_KEYS' => 'billing:' . hash('sha256', 'right')]);
        $log = fopen('php://memory', 'w+');
        self::assertIsResource($log);
        self::getContainer()->set('access_log', new Logger('info', $log));

        // WHEN
        $response = self::ask($client, $method, $path, $key === null ? [] : ['HTTP_APPLICATION_KEY' => $key]);

        // THEN
        self::assertSame($status, $response->getStatusCode());

        rewind($log);
        self::assertSame($status === 401, str_ends_with($line = (string) stream_get_contents($log), "[info] Access refused with 401: no known application key. Profile: not known.\n"), $line);

        if ($status === 401) {
            self::assertSame(['application/problem+json', 'Application-Key'], [$response->headers->get('Content-Type'), $response->headers->get('WWW-Authenticate')]);
            self::assertStringNotContainsString('wrong', (string) $response->getContent());
        }
    }

    #[TestWith(['PUT', '/objects/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'])]
    #[TestWith(['DELETE', '/objects/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'])]
    #[TestWith(['POST', '/objects/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11/revisions/1/restore'])]
    #[TestWith(['PUT', '/files/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11?field=scan', 'multipart/form-data'])]
    #[TestWith(['POST', '/writes'])]
    public function testAnApplicationCannotSignAsAnother(string $method, string $path, string $contentType = 'application/json'): void
    {
        // GIVEN
        $client = self::at(['TRUSTED_CALLERS' => 'key', 'APPLICATION_KEYS' => 'billing:' . hash('sha256', 'right')]);
        $answers = [];

        // WHEN
        foreach (['archive/anna', 'billing/anna'] as $identity) {
            $answers[$identity] = (string) self::ask($client, $method, $path, ['HTTP_APPLICATION_KEY' => 'right', 'HTTP_CALLER_IDENTITY' => $identity, 'CONTENT_TYPE' => $contentType])->getContent();
        }

        // THEN
        self::assertStringContainsString('"header":"Caller-Identity"', $answers['archive/anna']);
        self::assertStringNotContainsString('"header":"Caller-Identity"', $answers['billing/anna']);
    }

    /** @param array<mixed> $settings */
    private static function at(array $settings): KernelBrowser
    {
        $_ENV = array_merge($_ENV, $settings);
        $client = self::createClient();
        $client->disableReboot();
        self::migrate();

        return $client;
    }

    /** @param array<string, string> $server */
    private static function ask(KernelBrowser $client, string $method, string $path, array $server = []): Response
    {
        $client->request($method, $path, server: $server);

        return $client->getResponse();
    }

    private static function isClosed(Response $response): bool
    {
        return $response->getStatusCode() === 404 && str_contains((string) $response->getContent(), self::CLOSED);
    }

    /** @return iterable<array{string, string, string, mixed}> name, method, an address, door */
    private static function routes(): iterable
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach ($router->getRouteCollection() as $name => $route) {
            self::assertNotEmpty($route->getMethods(), $name);
            $path = strtr($route->getPath(), ['{type}' => 'order', '{name}' => 'order', '{id}' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', '{revision}' => '1', '{number}' => '1']);
            self::assertStringNotContainsString('{', $path);

            foreach ($route->getMethods() as $method) {
                yield [$name, $method, $path, $route->getDefault(Door::DEFAULT)];
            }
        }
    }
}
