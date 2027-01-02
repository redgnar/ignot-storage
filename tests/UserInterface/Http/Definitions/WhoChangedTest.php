<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Definitions;

use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Log\Logger;

final class WhoChangedTest extends ApiTestCase
{
    private const string ONE = '{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "max_length": 9, "filterable": true, "classification": "public", "description": "Its name."}, {"name": "size", "kind": "integer", "filterable": true, "classification": "public", "description": "Its size."}]}';

    /** @var array<mixed> */
    private array $environment;

    /** @var resource */
    private $log;

    protected function setUp(): void
    {
        $this->environment = $_ENV;
        $_ENV['TRUSTED_CALLERS'] = 'key';
        $_ENV['APPLICATION_KEYS'] = 'billing:' . hash('sha256', 'right');
        parent::setUp();
        $log = fopen('php://memory', 'w+');
        self::assertIsResource($log);
        $this->log = $log;
        self::getContainer()->set('access_log', new Logger('info', $log));
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        parent::tearDown();
    }

    #[TestWith([null, 'billing'])]
    #[TestWith(['billing/anna', 'billing/anna'])]
    public function testEachChangeIsKeptAndLoggedOnceWithWhoMadeIt(?string $sent, string $kept): void
    {
        // GIVEN
        $profile = '{"description": "Reads.", "types": {"unit": {"classifications": {"public": "%s"}}}}';
        $migration = \sprintf('{"definition": %s, "steps": [{"cast": {"field": "name", "on_error": "null"}}]}', strtr(self::ONE, ['"max_length": 9' => '"max_length": 8']));
        $requests = [
            ['POST', '/types', self::ONE, 201, 'type defined, unit'],
            ['PUT', '/types/unit', strtr(self::ONE, ['"max_length": 9' => '"max_length": 19']), 204, 'type changed, unit'],
            ['PUT', '/types/unit/lookups', '{"lookups": [{"equal": ["name", "size"]}]}', 204, 'lookups changed, unit'],
            ['PUT', '/profiles/reader', \sprintf($profile, 'show'), 201, 'profile saved, reader'],
            ['PUT', '/profiles/reader', \sprintf($profile, 'mask'), 204, 'profile saved, reader'],
            ['DELETE', '/profiles/reader', null, 204, 'profile deleted, reader'],
            ['POST', '/types/unit/migrations', $migration, 202, 'migration started, unit'],
        ];

        $address = '';

        foreach ($requests as [$method, $path, $body, $status, $line]) {
            // WHEN
            $answer = $this->send($method, $path, $body, caller: $sent, headers: ['Application-Key' => 'right']);

            // THEN
            $address = (string) $answer->headers->get('Location');
            self::assertSame($status, $answer->getStatusCode(), $line . $answer->getContent());
            self::assertStringEndsWith(\sprintf("[info] Definitions: %s. By: %s.\n", $line, $kept), $logged = $this->logged());
            self::assertSame(1, substr_count($logged, 'Definitions: '));

            // WHEN
            if ($method === 'PUT') {
                $this->send($method, $path, $body, caller: 'billing/other', headers: ['Application-Key' => 'right']);

                // THEN
                self::assertStringNotContainsString('Definitions: ', $this->logged(), 'The same again is no change.');
            }

            if (!str_contains($path, 'reader')) {
                self::assertSame($kept, $this->connection()->fetchOne("SELECT changed_by FROM types WHERE name = 'unit'"), $line);
            } elseif ($method === 'PUT') {
                self::assertSame($kept, $this->connection()->fetchOne('SELECT changed_by FROM profiles'));
            }
        }

        // WHEN
        $this->send('DELETE', $address, caller: $sent, headers: ['Application-Key' => 'right']);
        $this->send('DELETE', $address, caller: $sent, headers: ['Application-Key' => 'right']);

        // THEN
        self::assertSame(1, substr_count($logged = $this->logged(), 'Definitions: '));
        self::assertStringContainsString(\sprintf('Definitions: migration abandoned, unit. By: %s.', $kept), $logged);
    }

    public function testNobodySignsAsAnotherApplication(): void
    {
        // WHEN
        $answer = $this->send('POST', '/types', self::ONE, caller: 'archive', headers: ['Application-Key' => 'right']);

        // THEN
        self::assertProblem(400, [['header' => 'Caller-Identity', 'code' => 'header.not_valid']], $answer);
    }

    private function logged(): string
    {
        rewind($this->log);
        $lines = (string) stream_get_contents($this->log);
        ftruncate($this->log, 0);
        rewind($this->log);

        return $lines;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
