<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http;

use App\Tests\MigratesDatabase;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

abstract class ApiTestCase extends WebTestCase
{
    use MigratesDatabase;

    private static ?ResponseValidator $contract = null;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The database lives in the memory of one kernel.
        $this->client->disableReboot();
        self::migrate();
    }

    /**
     * Every answer of an endpoint but a failure is checked against docs/openapi.yaml.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $files
     */
    protected function send(string $method, string $uri, ?string $body = null, string $type = 'application/json', ?string $caller = null, array $headers = [], array $files = []): Response
    {
        $server = ['CONTENT_TYPE' => $type] + ($caller === null ? [] : ['HTTP_CALLER_IDENTITY' => $caller]);

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtr(strtoupper($name), '-', '_')] = $value;
        }

        $this->client->request($method, $uri, files: $files, server: $server, content: $body);
        $response = $this->client->getResponse();
        $route = $this->client->getRequest()->attributes->get('_route');

        if (\is_string($route) && $response->getStatusCode() !== Response::HTTP_INTERNAL_SERVER_ERROR) {
            $router = self::getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            $path = $router->getRouteCollection()->get($route)?->getPath();
            self::assertNotNull($path);
            self::contract()->validate(
                new OperationAddress($path, strtolower($method)),
                new PsrHttpFactory(...array_fill(0, 4, new Psr17Factory()))->createResponse($response),
            );
        }

        return $response;
    }

    /** What a streamed answer sent. */
    protected function bytes(): string
    {
        return $this->client->getInternalResponse()->getContent();
    }

    /** @return array<mixed> */
    protected static function json(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, string|list<string>>> $errors without their messages */
    protected static function assertProblem(int $status, array $errors, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $problem = self::json($response);
        self::assertSame($status, $problem['status']);
        self::assertSame($errors, array_map(
            static fn(mixed $error): array => array_diff_key((array) $error, ['message' => true]),
            (array) ($problem['errors'] ?? []),
        ));
    }

    private static function contract(): ResponseValidator
    {
        return self::$contract ??= new ValidatorBuilder()->fromYamlFile(\dirname(__DIR__, 3) . '/docs/openapi.yaml')->getResponseValidator();
    }
}
