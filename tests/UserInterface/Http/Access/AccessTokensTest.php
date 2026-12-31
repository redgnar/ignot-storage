<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\UserInterface\Http\Access\AccessTokenRequestResolver;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class AccessTokensTest extends AccessApiTestCase
{
    private const string REQUEST = '{"profile": "unit_worker", "values": {"unit": "' . self::UNIT . '"}, "actor": "u-17"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('PUT', '/profiles/unit_worker', self::PROFILE);
    }

    public function testTheTokenIsInTheAnswerAndOnlyItsHashIsKept(): void
    {
        // WHEN
        $response = $this->send('POST', '/access-tokens', self::REQUEST);

        // THEN
        $token = self::json($response)['token'];
        self::assertIsString($token);
        self::assertSame(201, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM access_tokens');
        self::assertSame([hash('sha256', $token)], array_column($rows, 'hash'));
        self::assertStringNotContainsString($token, json_encode($rows, \JSON_THROW_ON_ERROR));
    }

    #[TestWith(['', 900])]
    #[TestWith([', "valid_for": 86400', 86_400])]
    #[TestWith([', "only": {"type": "contract", "id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11", "file": "scan"}', 60])]
    public function testTheAnswerSaysWhenItEnds(string $members, int $seconds): void
    {
        // GIVEN
        $before = time();

        // WHEN
        $response = $this->send('POST', '/access-tokens', substr(self::REQUEST, 0, -1) . $members . '}');

        // THEN
        $end = self::json($response)['ends_at'];
        self::assertIsString($end);
        self::assertStringEndsWith('Z', $end);
        self::assertEqualsWithDelta($before + $seconds, new \DateTimeImmutable($end)->getTimestamp(), 5);
    }

    public function testEveryFindingIsAtItsPointer(): void
    {
        self::assertProblem(422, [
            ['pointer' => '/valid_for', 'code' => 'token.too_long_for_a_file'],
            ['pointer' => '/values/year', 'code' => 'token.unknown_value'],
            ['pointer' => '/values/unit', 'code' => 'token.value_not_valid'],
            ['pointer' => '/only/file', 'code' => 'token.not_one_file'],
        ], $this->send('POST', '/access-tokens', '{"profile": "unit_worker", "values": {"unit": "a", "year": 1}, "actor": "u-17", "valid_for": 301, "only": {"type": "contract", "id": "' . self::UNIT . '", "file": "title"}}'));
        self::assertProblem(422, [['pointer' => '/values/unit', 'code' => 'token.missing_value']], $this->send('POST', '/access-tokens', '{"profile": "unit_worker", "actor": "u-17"}'));
        self::assertProblem(422, [['pointer' => '/profile', 'code' => 'token.unknown_profile']], $this->send('POST', '/access-tokens', '{"profile": "nobody", "actor": "u-17"}'));
        self::assertProblem(422, [['pointer' => '/fields', 'code' => 'schema.additionalProperties']], $this->send('POST', '/access-tokens', substr(self::REQUEST, 0, -1) . ', "fields": {}}'));
    }

    public function testABodyThatCannotBeReadIsRefused(): void
    {
        // GIVEN
        $largest = str_pad(self::REQUEST, AccessTokenRequestResolver::MAX_BYTES);

        // THEN
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->send('POST', '/access-tokens', '{'));
        self::assertProblem(415, [], $this->send('POST', '/access-tokens', self::REQUEST, 'text/plain'));
        self::assertProblem(413, [], $this->send('POST', '/access-tokens', $largest . ' '));
        self::assertSame(201, $this->send('POST', '/access-tokens', $largest)->getStatusCode());
    }

    public function testAWithdrawnTokenIsNotKept(): void
    {
        // GIVEN
        [$first, $second] = [$this->token(), $this->token()];

        // WHEN
        $statuses = array_map(fn(string $scheme): int => $this->send('DELETE', '/access-tokens', headers: ['Authorization' => $scheme . ' ' . $first])->getStatusCode(), ['Bearer', 'bearer']);

        // THEN
        self::assertSame([204, 204], $statuses);
        self::assertSame([hash('sha256', $second)], $this->connection()->fetchFirstColumn('SELECT hash FROM access_tokens'));
    }

    public function testATokenThatCannotBeOneIsNotRepeated(): void
    {
        foreach ([null, 'Bearer', 'Bearer secret+text', 'Basic ' . str_repeat('a', 43)] as $header) {
            // WHEN
            $response = $this->send('DELETE', '/access-tokens', headers: $header === null ? [] : ['Authorization' => $header]);

            // THEN
            self::assertProblem(400, [['header' => 'Authorization', 'code' => 'header.not_valid']], $response);
            self::assertStringNotContainsString('secret', (string) $response->getContent());
        }
    }

    public function testADeletedProfileTakesItsTokensWithIt(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/auditor', '{"description": "B.", "types": {"unit": {}}}');
        $this->token();
        $this->send('POST', '/access-tokens', '{"profile": "auditor", "actor": "u-17"}');

        // WHEN
        $this->send('DELETE', '/profiles/unit_worker');

        // THEN
        self::assertSame(['auditor'], $this->connection()->fetchFirstColumn('SELECT profile FROM access_tokens'));
    }

    public function testTheCommandRemovesTokensThatHaveEnded(): void
    {
        // GIVEN
        [$ended, $valid] = [$this->token(), $this->token()];
        $this->connection()->update('access_tokens', ['ends_at' => '2026-01-01 00:00:00'], ['hash' => hash('sha256', $ended)]);

        // THEN
        self::assertSame([0, "Access tokens removed: 1\n"], $this->purge());
        self::assertSame([hash('sha256', $valid)], $this->connection()->fetchFirstColumn('SELECT hash FROM access_tokens'));
        self::assertSame([0, ''], $this->purge());
    }

    private function token(): string
    {
        $token = self::json($this->send('POST', '/access-tokens', self::REQUEST))['token'];
        self::assertIsString($token);

        return $token;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /** @return array{int, string} */
    private function purge(): array
    {
        self::assertNotNull(self::$kernel);
        $command = new CommandTester(new Application(self::$kernel)->find('app:access-tokens:purge'));

        return [$command->execute([]), $command->getDisplay()];
    }
}
