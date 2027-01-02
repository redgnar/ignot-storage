<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

final class DocumentedConnectionTest extends ApiTestCase
{
    public function testEveryDocumentedRequestIsAcceptedInItsOrder(): void
    {
        // GIVEN
        $document = file_get_contents(\dirname(__DIR__, 3) . '/docs/connecting.md');
        self::assertIsString($document);
        $count = preg_match_all('/```http\n([A-Z]+) (\S+?)(?:\?(\N+))?\n((?:[\w-]+: \N+\n)*)(?:\n(.+?))?```/s', $document, $requests, \PREG_SET_ORDER);
        self::assertSame(substr_count($document, '```http'), $count);
        $tokens = $answers = $formerName = [];

        // WHEN
        foreach ($requests as $request) {
            [, $method, $path, $query, $lines] = $request;
            $body = $request[5] ?? null;
            $uri = $path . ($query === '' ? '' : '?' . self::encoded($query));
            $response = $this->send($method, $uri, $body, headers: self::headers($lines, $tokens));
            self::assertTrue($response->isSuccessful(), $method . ' ' . $uri . ': ' . $response->getContent());
            $answers[$method . ' ' . $path . ($query === '' ? '' : '?' . $query)] = $response;

            if ($path === '/access-tokens') {
                $tokens[self::member($body, 'profile')] = self::member($response->getContent(), 'token');
            }

            if (str_ends_with($path, '/migrations')) {
                $this->runMigrations();
                $formerName[] = $this->send('GET', '/objects/inspection?select=result', headers: ['Authorization' => 'Bearer ' . $tokens['partner']])->getStatusCode();
            }
        }

        // THEN
        self::assertSame([200, 400], $formerName);
        self::assertSame([['done_on' => '2026-12-01', 'result' => 'failed', 'machine' => ['id' => '0195c1a2-7b3e-7f10-9c44-000000000001', 'name' => 'Lathe 1']]], self::contents($answers["GET /objects/inspection?filter=result == 'failed'&sort=-done_on&select=done_on,result,machine{name}"]));
        self::assertCount(1, self::contents($answers['GET /objects/inspection?select=*,machine{name}']));
        self::assertSame([], self::contents($answers['GET /objects/inspection?filter=outcome == null']));
        $token = ['Authorization' => 'Bearer ' . $tokens['partner']];
        self::assertSame('3.0', self::json($this->send('GET', '/types/inspection', headers: $token))['version']);
        self::assertSame(['machine' => '0195c1a2-7b3e-7f10-9c44-000000000001', 'workshop' => 'north', 'done_on' => '2026-12-01', 'outcome' => 'failed'], self::contents($this->send('GET', '/objects/inspection', headers: $token))[0]);
        self::assertSame(403, $this->send('GET', '/changes/inspection', headers: $token)->getStatusCode());
        self::assertProblem(400, [['parameter' => 'filter', 'code' => 'query.unknown_field']], $this->send('GET', '/objects/inspection?' . self::encoded("filter=machine.workshop == 'north'"), headers: $token));
    }

    private function runMigrations(): void
    {
        self::assertNotNull(self::$kernel);
        self::assertSame(0, new CommandTester(new Application(self::$kernel)->find('app:migrations:run'))->execute([]));
    }

    private static function encoded(string $query): string
    {
        return implode('&', array_map(static fn(string $parameter): string => implode('=', array_map(rawurlencode(...), explode('=', $parameter, 2))), explode('&', $query)));
    }

    /**
     * @param array<string, string> $tokens by their profiles
     *
     * @return array<string, string>
     */
    private static function headers(string $lines, array $tokens): array
    {
        $headers = [];
        preg_match_all('/^([\w-]+): (.+)$/m', $lines, $found, \PREG_SET_ORDER);

        foreach ($found as [, $name, $value]) {
            $headers[$name] = (string) preg_replace_callback('/\{token of (\w+)\}/', static fn(array $of): string => $tokens[$of[1]], $value);
        }

        return $headers;
    }

    private static function member(string|false|null $json, string $name): string
    {
        $value = ((array) json_decode((string) $json, true, flags: \JSON_THROW_ON_ERROR))[$name] ?? null;
        self::assertIsString($value);

        return $value;
    }

    /** @return list<mixed> */
    private static function contents(Response $response): array
    {
        $objects = self::json($response)['objects'] ?? null;
        self::assertIsArray($objects);

        return array_column($objects, 'content');
    }
}
