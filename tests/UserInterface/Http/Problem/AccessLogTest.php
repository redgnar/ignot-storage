<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Problem;

use App\Tests\UserInterface\Http\ApiTestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Log\Logger;

final class AccessLogTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    public function testEachRefusalIsOneLineThatHoldsNoSecret(): void
    {
        // GIVEN
        $file = fopen('php://memory', 'w+');
        self::assertIsResource($file);
        self::getContainer()->set('access_log', new Logger('info', $file));
        $this->defineContract();
        $usual = $this->token();
        $forFile = $this->token(\sprintf(', "only": {"type": "contract", "id": "%s", "file": "scan"}', self::ID));
        $list = '/objects/contract?filter=number%20%3E%207';

        // WHEN
        $refused = [
            $this->read($list, null),
            $this->read($list, 'short'),
            $this->read($list, str_repeat('a', \strlen($usual))),
            $this->read($list . '&access_token=' . $forFile, $usual),
            $this->read($list . '&access_token=' . $usual, null),
            $this->read($list, $forFile),
            $this->read('/changes/contract', $usual),
        ];
        $this->profile('"filter": "number != given.n and number != given.m"', '"n", "m"');
        $refused[] = $this->read($list, $usual);
        $this->profile('"filter": "code == given.n"', '"n"');
        $refused[] = $this->read($list, $usual);
        $this->profile('"classifications": {}', '');
        $refused[] = $this->read($list, $usual);
        $this->read('/objects/contract/' . self::ID, null, 'HEAD');
        $this->read('/objects/nothing', $this->token(values: '{}'));

        // THEN
        self::assertSame([401, 401, 401, 401, 401, 403, 403, 401, 401, 403], array_map(static fn(Response $response): int => $response->getStatusCode(), $refused));
        rewind($file);
        $lines = array_map(static fn(string $line): string => (string) preg_replace('/^\S+ \[info\] /', '', $line), array_values(array_filter(explode("\n", trim((string) stream_get_contents($file))), static fn(string $line): bool => !str_contains($line, '] Definitions: '))));
        self::assertSame([
            'Access refused with 401: no token, or a malformed one. Profile: not known.',
            'Access refused with 401: no token, or a malformed one. Profile: not known.',
            'Access refused with 401: an unknown or withdrawn token. Profile: not known.',
            'Access refused with 401: a token in the header and in the address. Profile: not known.',
            'Access refused with 401: a token in the address that is not for one file. Profile: reader.',
            'Access refused with 403: the token is for one file. Profile: reader.',
            'Access refused with 403: changes are asked for with a filter in the profile. Profile: reader.',
            'Access refused with 401: the token has no value for a parameter. Profile: reader.',
            'Access refused with 401: a value of the token does not fit its field. Profile: reader.',
            'Access refused with 403: the profile shows nothing of the type, or does not fit it. Profile: reader.',
            'Access refused with 401: no token, or a malformed one. Profile: not known.',
        ], $lines);
    }

    public function testALogThatFailsChangesNoAnswer(): void
    {
        // GIVEN
        $before = $this->read('/types', null);
        self::ensureKernelShutdown();
        parent::setUp();
        self::getContainer()->set('access_log', new class extends AbstractLogger {
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('The disk is full.');
            }
        });

        // WHEN
        $answer = $this->read('/types', null);

        // THEN
        self::assertProblem(401, [], $answer);
        self::assertSame([$before->getContent(), 'Bearer'], [$answer->getContent(), $answer->headers->get('WWW-Authenticate')]);
    }

    private function defineContract(): void
    {
        $this->put('/types', '{"name": "contract", "description": "A contract.", "fields": [{"name": "number", "kind": "integer", "filterable": true, "max": 99, "classification": "public", "description": "Its number."}, {"name": "code", "kind": "text", "max_length": 5, "filterable": true, "classification": "public", "description": "Its code."}, {"name": "scan", "kind": "file", "classification": "public", "description": "A scan."}]}', 'POST');
        $this->profile('"filter": "number != given.n"', '"n"');
    }

    private function profile(string $rule, string $parameters): void
    {
        $rule = str_contains($rule, 'classifications') ? $rule : $rule . ', "classifications": {"public": "show"}';
        $this->put('/profiles/reader', \sprintf('{"description": "Reads.", "parameters": [%s], "types": {"contract": {%s}}}', $parameters, $rule));
    }

    private function token(string $more = '', string $values = '{"n": 7}'): string
    {
        $token = self::json($this->put('/access-tokens', \sprintf('{"profile": "reader", "actor": "u-17", "values": %s%s}', $values, $more), 'POST'))['token'];
        self::assertIsString($token);

        return $token;
    }

    private function put(string $path, string $body, string $method = 'PUT'): Response
    {
        $response = $this->send($method, $path, $body);
        self::assertTrue($response->isSuccessful(), (string) $response->getContent());

        return $response;
    }

    private function read(string $address, ?string $token, string $method = 'GET'): Response
    {
        return $this->send($method, $address, headers: ['Authorization' => $token === null ? null : 'Bearer ' . $token]);
    }
}
