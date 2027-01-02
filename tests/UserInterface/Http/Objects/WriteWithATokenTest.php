<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use Symfony\Component\HttpFoundation\Response;

final class WriteWithATokenTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string ADDRESS = '/objects/order/' . self::ID;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', <<<'JSON'
            {"name": "order", "description": "An order.", "versioned": true, "fields": [
                {"name": "number", "kind": "integer", "classification": "public", "description": "A number."},
                {"name": "note", "kind": "text", "classification": "internal", "description": "A note."},
                {"name": "scan", "kind": "file", "classification": "public", "description": "A scan."}
            ]}
            JSON);
        $this->token = $this->access()->token('writer', ['order' => ['classifications' => ['public' => 'write'], 'may' => ['create' => (object) [], 'change' => (object) []]]]);
    }

    public function testAnObjectIsCreatedAndChanged(): void
    {
        // WHEN
        [$created, $changed] = [$this->put('{"number": 1}'), $this->put('{"number": 2}', ['Expected-Revision' => '1'])];

        // THEN
        self::assertSame([201, self::ADDRESS, '1'], [$created->getStatusCode(), $created->headers->get('Location'), $created->headers->get('Object-Revision')]);
        self::assertSame([204, '2'], [$changed->getStatusCode(), $changed->headers->get('Object-Revision')]);
    }

    public function testATokenSaysWhoWrites(): void
    {
        // WHEN
        $response = $this->put('{"number": 1}', ['Caller-Identity' => 'u-17']);

        // THEN
        self::assertProblem(400, [['header' => 'Caller-Identity', 'code' => 'header.not_valid']], $response);
        self::assertSame(404, $this->send('GET', self::ADDRESS)->getStatusCode());
    }

    public function testATokenDoesNotBringBackWhatWasDeleted(): void
    {
        // GIVEN
        $this->put('{"number": 1}');
        self::assertSame(204, $this->send('DELETE', self::ADDRESS, caller: 'anna')->getStatusCode());

        // THEN
        self::assertSame(403, $this->put('{"number": 1}', query: '?restore=true')->getStatusCode());
        self::assertSame(410, $this->put('{"number": 1}')->getStatusCode());
    }

    public function testATokenForOneFileWritesNothing(): void
    {
        // GIVEN
        $issued = self::json($this->send('POST', '/access-tokens', json_encode(['profile' => 'writer', 'actor' => 'u-17', 'only' => ['type' => 'order', 'id' => self::ID, 'file' => 'scan']], \JSON_THROW_ON_ERROR)));
        self::assertIsString($issued['token'] ?? null);

        // THEN
        self::assertSame(403, $this->put('{"number": 1}', ['Authorization' => 'Bearer ' . $issued['token']])->getStatusCode());
        self::assertSame(403, $this->send('PUT', self::ADDRESS . '?access_token=' . $issued['token'], '{"number": 1}')->getStatusCode());
    }

    public function testNothingIsJudgedBeforeTheToken(): void
    {
        // THEN
        self::assertSame(401, $this->put('{', ['Authorization' => 'Bearer x', 'Expected-Revision' => 'x'], '?nothing=1')->getStatusCode());
        self::assertSame(415, $this->send('PUT', self::ADDRESS, '{}', 'text/plain', headers: ['Authorization' => 'Bearer ' . $this->token])->getStatusCode());
    }

    /** @param array<string, string> $headers */
    private function put(string $body, array $headers = [], string $query = ''): Response
    {
        return $this->send('PUT', self::ADDRESS . $query, $body, headers: $headers + ['Authorization' => 'Bearer ' . $this->token]);
    }
}
