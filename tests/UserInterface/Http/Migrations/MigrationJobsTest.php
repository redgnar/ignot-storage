<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Migrations;

use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

final class MigrationJobsTest extends ApiTestCase
{
    private const string OTHER = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', self::encoded(self::definition('contract', ['number', 'size', 'note'])));

        foreach (['{"number":"1","size":"12"}', '{"number":"2","size":"large","note":"x"}', '{"number":"3","size":"huge"}'] as $index => $object) {
            $this->send('PUT', self::object($index + 1), $object, caller: 'anna');
        }
    }

    public function testAMigrationIsStartedWatchedAndDone(): void
    {
        // WHEN
        $started = $this->start('null');

        // THEN
        self::assertSame(202, $started->getStatusCode(), (string) $started->getContent());
        $address = (string) $started->headers->get('Location');
        self::assertSame(['id' => substr($address, -36)], self::json($started));
        $waiting = self::json($this->send('GET', $address));
        self::assertSame(
            ['id' => substr($address, -36), 'state' => 'waiting', 'from' => '1.0', 'to' => '2.0', 'ended_at' => null, 'objects' => null, 'copied' => 0, 'failed' => 0, 'emptied' => [], 'obstacle' => null, 'profiles' => []],
            array_diff_key($waiting, ['created_at' => true]),
        );
        self::assertSame(['migrations' => [array_diff_key($waiting, ['profiles' => true])]], self::json($this->send('GET', '/types/contract/migrations')));

        // WHEN
        [$status, $lines] = $this->runAll();

        // THEN
        $done = self::json($this->send('GET', $address));
        self::assertSame(['switched', 3, 3, 0, [['field' => 'size', 'objects' => 2]]], [$done['state'], $done['objects'], $done['copied'], $done['failed'], $done['emptied']]);
        self::assertIsString($done['ended_at']);
        self::assertStringContainsString('"version":"2.0"', (string) $this->send('GET', '/types/contract')->getContent());
        self::assertSame(['size' => 12, 'number' => '1'], self::json($this->send('GET', self::object(1)))['content'] ?? null);
        self::assertSame(0, $status);
        self::assertSame([
            \sprintf('contract %s: copying, 0 of 3 objects copied, 0 do not pass', substr($address, -36)),
            \sprintf('contract %s: completing, 3 of 3 objects copied, 0 do not pass', substr($address, -36)),
            \sprintf('contract %s: switched, 3 of 3 objects copied, 0 do not pass', substr($address, -36)),
        ], $lines);
        self::assertProblem(409, [], $this->send('DELETE', $address));
        self::assertSame([0, []], $this->runAll());
    }

    public function testObjectsThatDoNotPassAreListedAPageAtATime(): void
    {
        // GIVEN
        $address = (string) $this->start('reject')->headers->get('Location');

        // WHEN
        [, $lines] = $this->runAll();
        $first = self::json($this->send('GET', $address . '/failed_objects?limit=1'));
        self::assertIsString($first['next']);
        $second = self::json($this->send('GET', $address . '/failed_objects?limit=1&cursor=' . $first['next']));

        // THEN
        $job = self::json($this->send('GET', $address));
        self::assertSame(['blocked', 1, 2, 'There are objects that do not pass.'], [$job['state'], $job['copied'], $job['failed'], $job['obstacle']]);
        self::assertSame([[2 => ['/size mapping.type']], substr(self::object(2), -36)], [self::failures($first), $first['next']]);
        self::assertSame([[3 => ['/size mapping.type']], null], [self::failures($second), $second['next']]);
        self::assertStringEndsWith('2 do not pass. There are objects that do not pass.', $lines[1] ?? '');

        // WHEN
        self::assertProblem(409, [], $this->send('PUT', self::object(1), '{"number":"4"}', caller: 'anna'));
        self::assertProblem(409, [], $this->start('null'));
        self::assertProblem(409, [], $this->send('PUT', '/types/contract/lookups', '{"lookups":[]}'));
        self::assertProblem(409, [], $this->send('PUT', '/types/contract', self::encoded(self::definition('contract', ['number', 'size', 'note', 'more']))));
        $statuses = array_map(fn(): int => $this->send('DELETE', $address)->getStatusCode(), [1, 2]);

        // THEN
        self::assertSame([204, 204], $statuses);
        self::assertSame(204, $this->send('PUT', self::object(1), '{"number":"4"}', caller: 'anna')->getStatusCode());
        self::assertSame(202, $this->start('null')->getStatusCode());
        self::assertSame(['waiting', 'abandoned'], array_column((array) self::json($this->send('GET', '/types/contract/migrations'))['migrations'], 'state'));
    }

    #[TestWith(['GET', ''])]
    #[TestWith(['DELETE', ''])]
    #[TestWith(['GET', '/failed_objects'])]
    public function testOnlyMigrationsOfTheTypeAreFound(string $method, string $rest): void
    {
        // GIVEN
        $this->send('POST', '/types', self::encoded(self::definition('book', ['title'])));
        $address = (string) $this->start('null')->headers->get('Location');

        // THEN
        self::assertProblem(404, [], $this->send($method, '/types/contract/migrations/' . self::OTHER . $rest));
        self::assertProblem(404, [], $this->send($method, '/types/nothing/migrations/' . self::OTHER . $rest));
        self::assertProblem(404, [], $this->send($method, str_replace('contract', 'book', $address) . $rest));
        self::assertProblem(400, [['parameter' => 'id', 'code' => 'path.not_valid']], $this->send($method, '/types/contract/migrations/7' . $rest));
    }

    #[TestWith(['limit=0', 'limit', 'query.not_valid'])]
    #[TestWith(['limit=101', 'limit', 'query.not_valid'])]
    #[TestWith(['cursor=7', 'cursor', 'query.not_valid'])]
    #[TestWith(['page=7', 'page', 'query.unknown_parameter'])]
    public function testAWrongPageIsRefused(string $query, string $parameter, string $code): void
    {
        self::assertProblem(400, [['parameter' => $parameter, 'code' => $code]], $this->send('GET', '/types/contract/migrations/' . self::OTHER . '/failed_objects?' . $query));
    }

    public function testATypeWithoutMigrationsHasAnEmptyList(): void
    {
        self::assertSame(['migrations' => []], self::json($this->send('GET', '/types/contract/migrations')));
        self::assertProblem(404, [], $this->send('GET', '/types/nothing/migrations'));
    }

    public function testAMigrationThatBreaksOffDoesNotStopTheOthers(): void
    {
        // GIVEN
        $address = (string) $this->start('null')->headers->get('Location');
        $this->send('POST', '/types', self::encoded(self::definition('book', ['title'])));
        $second = (string) $this->send('POST', '/types/book/migrations', self::encoded(['definition' => self::definition('book', ['name']), 'steps' => [['rename' => ['from' => 'title', 'to' => 'name']]]]))->headers->get('Location');
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('DROP TABLE data_contract_v1');

        // WHEN
        [$status, $lines] = $this->runAll();

        // THEN
        self::assertSame(1, $status);
        self::assertSame(['waiting', 'switched'], array_map(fn(string $one): mixed => self::json($this->send('GET', $one))['state'], [$address, $second]));
        self::assertCount(4, $lines);
        self::assertStringContainsString('broke off and is tried again by the next run: The database refused a statement with the error', $lines[0]);
        self::assertStringNotContainsString('data_contract_v1', implode($lines));
    }

    public function testASpeedBelowZeroIsRefused(): void
    {
        self::assertSame(2, $this->runAll(['--objects-per-second' => '-1'])[0]);
    }

    /**
     * @param array<mixed> $page
     *
     * @return array<int, list<string>> what is wrong with each object, by its number
     */
    private static function failures(array $page): array
    {
        $failures = [];

        foreach ((array) $page['failed_objects'] as $object) {
            self::assertIsArray($object);
            self::assertIsString($object['id']);
            self::assertIsArray($object['errors']);
            $failures[(int) substr($object['id'], -12)] = array_map(static function (mixed $error): string {
                self::assertIsArray($error);
                self::assertIsString($error['pointer']);
                self::assertIsString($error['code']);

                return $error['pointer'] . ' ' . $error['code'];
            }, array_values($object['errors']));
        }

        return $failures;
    }

    private function start(string $onError): Response
    {
        return $this->send('POST', '/types/contract/migrations', self::encoded([
            'definition' => ['fields' => [self::field('size', 'integer'), self::field('number')]] + self::definition('contract', []),
            'steps' => [['cast' => ['field' => 'size', 'on_error' => $onError]], ['remove' => ['field' => 'note']]],
        ]));
    }

    /**
     * @param array<string, string> $options
     *
     * @return array{int, list<string>} the exit code and the lines
     */
    private function runAll(array $options = []): array
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('app:migrations:run'));
        $status = $tester->execute($options);

        return [$status, array_values(array_filter(array_map(trim(...), explode("\n", $tester->getDisplay())), static fn(string $line): bool => $line !== ''))];
    }

    private static function object(int $number): string
    {
        return \sprintf('/objects/contract/0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }

    /** @param array<string, mixed> $document */
    private static function encoded(array $document): string
    {
        return json_encode($document, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    private static function definition(string $name, array $fields): array
    {
        return ['name' => $name, 'description' => 'A type.', 'fields' => array_map(static fn(string $field): array => self::field($field), $fields)];
    }

    /** @return array<string, string> */
    private static function field(string $name, string $kind = 'text'): array
    {
        return ['name' => $name, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'];
    }
}
