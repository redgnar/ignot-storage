<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Application\Access\Reader;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\AccessTokenText;
use App\Tests\MigratesDatabase;
use App\Tests\StoredAccess;
use App\UserInterface\Http\Door\Door;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/** Walks every route, so that a new one that reads cannot forget the token. */
final class ReadingNeedsATokenTest extends WebTestCase
{
    use MigratesDatabase;

    /** What says nothing about a type or an object. The profiles are at the management door only. */
    private const array OPEN = ['health', 'get_profile', 'list_profiles'];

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

    #[TestWith([Door::Management])]
    #[TestWith([Door::Public])]
    public function testEveryRouteThatReadsRefusesWhoeverHasNoTokenInTheSameWords(Door $door): void
    {
        // GIVEN
        $_ENV['DOOR'] = $door->value;
        $client = self::createClient();
        $client->disableReboot();
        self::migrate();
        $access = StoredAccess::in(self::getContainer());
        $valid = $access->token('reader', ['order' => []]);
        $withdrawn = $access->token('reader', ['order' => []]);
        $tokens = self::getContainer()->get(AccessTokenRepository::class);
        self::assertInstanceOf(AccessTokenRepository::class, $tokens);
        $tokens->remove(new AccessTokenHash(hash('sha256', $withdrawn)));
        $unfit = $access->token('unfit', ['order' => []]);
        $access->token('unfit', ['order' => ['filter' => 'a == given.a']], ['a' => 1]);
        $headers = [
            'none' => null,
            'empty' => '',
            'malformed' => 'Bearer x',
            'another scheme' => 'Basic ' . $valid,
            'unknown' => 'Bearer ' . AccessTokenText::random()->value,
            'expired' => 'Bearer ' . $access->token('reader', ['order' => []], end: '-1 second'),
            'withdrawn' => 'Bearer ' . $withdrawn,
            'of a profile that asks for more now' => 'Bearer ' . $unfit,
        ];
        $walked = [];

        foreach (self::reading() as $name => $route) {
            if (!$door->answers($route->getDefault(Door::DEFAULT))) {
                continue;
            }

            $walked[] = $name;
            $path = self::address($route);
            $asked = array_map(static fn(?string $header): Response => self::ask($client, 'GET', $path, $header), $headers) + [
                'in the address' => self::ask($client, 'GET', $path . '?access_token=' . $valid),
                'a list in the address' => self::ask($client, 'GET', $path . '?access_token[]=' . $valid),
                'in both places' => self::ask($client, 'GET', $path . '?access_token=' . $valid, 'Bearer ' . $valid),
                'with a query that is wrong too' => self::ask($client, 'GET', $path . '?nothing=1'),
            ];

            foreach ($asked as $case => $response) {
                // THEN
                self::assertSame([401, 'Bearer', 'application/problem+json'], [$response->getStatusCode(), $response->headers->get('WWW-Authenticate'), $response->headers->get('Content-Type')], $name . ', ' . $case);
                self::assertSame($asked['none']->getContent(), $response->getContent(), $name . ', ' . $case);
                self::assertKeptByNobody($response);
            }

            self::ask($client, 'GET', $path . '?a=1&access_token=' . $valid);
            self::assertStringEndsWith('?a=1', $client->getRequest()->getUri(), 'The address is logged.');
            self::assertSame(401, self::ask($client, 'HEAD', $path)->getStatusCode(), $name);
            $let = self::ask($client, 'GET', $path, 'Bearer ' . $valid);
            self::assertContains($let->getStatusCode(), [200, 404], $name);
            self::assertKeptByNobody($let);
        }

        self::assertGreaterThan(8, \count($walked));
    }

    public function testNothingAnActionReadsWithForgetsWhoReads(): void
    {
        // GIVEN
        self::createClient();

        foreach (self::reading() as $name => $route) {
            $action = $route->getDefault('_controller');
            self::assertTrue(\is_string($action) && class_exists($action), $name);

            // THEN
            self::assertSame(Reader::class, self::firstArgument($action), $name);

            foreach (new \ReflectionClass($action)->getConstructor()?->getParameters() ?? [] as $used) {
                $class = (string) $used->getType();

                if (str_starts_with($class, 'App\Application\\')) {
                    self::assertTrue(class_exists($class), $name);
                    self::assertSame(Reader::class, self::firstArgument($class), $class);
                }
            }
        }
    }

    private static function assertKeptByNobody(Response $response): void
    {
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
    }

    /** @param class-string $class */
    private static function firstArgument(string $class): string
    {
        return (string) (new \ReflectionMethod($class, '__invoke')->getParameters()[0] ?? null)?->getType();
    }

    /** @return iterable<string, Route> */
    private static function reading(): iterable
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach ($router->getRouteCollection() as $name => $route) {
            if (\in_array('GET', $route->getMethods(), true) && !\in_array($name, self::OPEN, true)) {
                yield $name => $route;
            }
        }
    }

    private static function address(Route $route): string
    {
        return strtr($route->getPath(), ['{type}' => 'order', '{name}' => 'order', '{id}' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', '{revision}' => '1']);
    }

    private static function ask(KernelBrowser $client, string $method, string $address, ?string $authorization = null): Response
    {
        $client->request($method, $address, server: $authorization === null ? [] : ['HTTP_AUTHORIZATION' => $authorization]);

        return $client->getResponse();
    }
}
