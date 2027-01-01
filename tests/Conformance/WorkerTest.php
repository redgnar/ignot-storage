<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Types\Field\FileMaxSize;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\StoredAccess;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class WorkerTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testAnAnswerDoesNotDependOnTheRequestsBefore(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50, 'filterable' => true], ['name' => 'points', 'kind' => 'integer', 'filterable' => true]]);
        $this->define('broken', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $this->connection->executeStatement('DROP TABLE data_broken_v1');
        $this->differences = ['Missing table data_broken_v1'];

        foreach ([1 => 'one', 2 => 'two', 3 => 'three'] as $number => $title) {
            $this->write($this->connection, 'ticket', $number, \sprintf('{"title": "%s", "points": %d}', $title, $number));
        }

        $requests = [
            ['GET', '/objects/ticket?limit=2&sort=-points'],
            ['GET', '/objects/ticket?select=title&filter=' . rawurlencode("points > 1 and title != 'two'")],
            ['GET', '/objects/ticket?filter=nonsense&sort=nothing'],
            ['GET', '/objects/broken'],
            ['PUT', '/objects/ticket/' . self::id(1), '{"title": 7, "other": 1}'],
            ['GET', '/objects/ticket/' . self::id(2)],
            ['GET', '/objects/ticket/' . self::id(9)],
            ['GET', '/types/ticket'],
        ];
        $token = $this->token('ticket', 'broken');
        $this->server = new RunningServer('http.pool.debug=true');
        $fresh = $this->answers($requests, $token);
        $this->server->stop();

        // WHEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $forwards = $this->answers($requests, $token);
        $backwards = $this->answers(array_reverse($requests), $token);

        // THEN
        self::assertSame([200, 200, 400, 500, 422, 200, 404, 200], array_column($fresh, 0));
        self::assertSame($fresh, $forwards);
        self::assertSame($fresh, array_reverse($backwards));
        self::assertCount(1, $worker);
        self::assertSame($worker, $this->server->workers());
    }

    /** What lists compare is the one thing a worker keeps from request to request on purpose. CountLists bounds it. */
    public function testAWorkerCountsListsBetweenRequestsAndBothDoorsAddUp(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50, 'filterable' => true]]);
        $token = $this->token('ticket');
        $answers = [];

        foreach (['management', 'public'] as $door) {
            $this->server = new RunningServer('http.pool.num_workers=1', \sprintf('server.command=env DOOR=%s php -d memory_limit=256M public/index.php', $door));
            $worker = $this->server->workers();

            // WHEN
            foreach (['secret1', 'secret2', 'secret3'] as $title) {
                $answers[] = $this->server->answer('GET', '/objects/ticket?filter=' . rawurlencode(\sprintf('title == "%s"', $title)), token: $token);
            }

            // THEN
            self::assertSame($worker, $this->server->workers());
            $this->server->stop();
        }

        self::assertSame([200], array_values(array_unique(array_column($answers, 0))));
        self::assertCount(1, array_unique(array_column($answers, 1)));
        // The first list of each worker is written at once. The others were to wait for half a minute.
        $rows = $this->connection->fetchAllAssociative('SELECT calls, shape FROM list_shapes');
        self::assertEquals([['calls' => 2, 'shape' => '{"filter":{"field":"title","is":"=="},"profile":null,"sort":null,"descending":false}']], $rows);
    }

    public function testAWriteIsKeptUnderItsOwnCaller(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $this->server = new RunningServer('http.pool.num_workers=1');

        // WHEN
        $statuses = [];

        foreach ([[1, 'anna', 'a'], [2, 'jan', 'b'], [1, 'ewa', 'c']] as [$number, $caller, $title]) {
            $statuses[] = $this->server->answer('PUT', '/objects/ticket/' . self::id($number), \sprintf('{"title": "%s"}', $title), $caller)[0];
        }

        // THEN
        self::assertSame([201, 201, 204], $statuses);
        self::assertSame(
            [['anna', 'ewa'], ['jan', 'jan']],
            $this->connection->fetchAllNumeric('SELECT created_by, updated_by FROM data_ticket_objects ORDER BY id'),
        );
    }

    public function testAWorkerTakesAndGivesTheLargestFileAndRefusesALargerDocument(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'scan', 'kind' => 'file']]);
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $path = tempnam(sys_get_temp_dir(), 'file');
        self::assertIsString($path);

        try {
            $file = new \SplFileObject($path, 'w');
            $file->ftruncate(FileMaxSize::MAX);
            $address = '/files/ticket/' . self::id(1) . '?field=scan';

            // WHEN
            $first = $this->server->upload($address, $path, 'żółć.pdf', 'Application/PDF');
            $second = $this->server->upload($address, $path, 'żółć.pdf', 'application/pdf');
            $hash = hash_file('sha256', $path);
            $named = $this->server->answer('PUT', '/objects/ticket/' . self::id(1), \sprintf('{"scan": "%s"}', self::id(1)))[0];
            $download = $this->server->download('/files/ticket/' . self::id(1), $this->token('ticket'));
            $file->fwrite('x');
            $file->ftruncate(FileMaxSize::MAX + 1);
            $larger = $this->server->upload('/files/ticket/' . self::id(2) . '?field=scan', $path, 'a.pdf', 'application/pdf');
            $document = $this->server->answer('PUT', '/objects/ticket/' . self::id(3), str_repeat(' ', 64 * 1024 * 1024))[0];
        } finally {
            unlink($path);
        }

        // THEN
        self::assertSame([201, 204, 201, 413, 413], [$first, $second, $named, $larger, $document]);
        self::assertSame([200, FileMaxSize::MAX, $hash], $download);
        self::assertSame($worker, $this->server->workers());
        self::assertSame([['żółć.pdf', 'application/pdf']], $this->connection->fetchAllNumeric('SELECT name, media_type FROM data_ticket_files'));
        self::assertSame(FileMaxSize::MAX, filesize('/tmp/files/ticket/' . self::id(1)));
    }

    public function testAWorkerGoesOnWithWhatOthersMadeOfAType(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 5];
        $this->define('ticket', [$a], versioned: true);
        $token = $this->token('ticket');
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $object = '/objects/ticket/' . self::id(1);
        $before = [$this->server->answer('PUT', $object, '{"a":"old"}')[0], $this->server->answer('PUT', $object, '{"a":"longer","b":1}')[0], $this->server->answer('GET', '/objects/ticket?filter=b%3E0', token: $token)[0]];

        // WHEN
        $this->changeType(self::definitionOf('ticket', [['max_length' => 10] + $a, ['name' => 'b', 'kind' => 'integer', 'filterable' => true]], versioned: true));
        $written = $this->server->answer('PUT', $object, '{"a":"longer","b":1}')[0];
        [$found, $list] = $this->server->answer('GET', '/objects/ticket?filter=b%3E0', token: $token);
        [, $revision] = $this->server->answer('GET', $object . '/revisions/1', token: $token);

        // THEN
        self::assertSame([201, 422, 400], $before);
        self::assertSame([204, 200], [$written, $found]);
        self::assertStringContainsString('"content":{"a":"longer","b":1}', $list);
        self::assertStringContainsString('"content":{"a":"old","b":null}', $revision);
        self::assertSame($worker, $this->server->workers());
    }

    public function testNoWriteIsLostOrRefusedBesideAChange(): void
    {
        // GIVEN
        $a = ['name' => 'a', 'kind' => 'text', 'max_length' => 60, 'required' => true];
        $this->define('ticket', [$a]);
        $token = $this->token('ticket');
        $this->server = new RunningServer('http.pool.num_workers=4');
        $new = self::json(self::definitionOf('ticket', [['required' => false, 'filterable' => true] + $a, ['name' => 'b', 'kind' => 'integer', 'filterable' => true], ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'city', 'kind' => 'text']]]]));
        $writes = array_map(static fn(int $number): array => ['/objects/ticket/' . self::id($number), \sprintf('{"a":"%d"}', $number)], range(1, 600));
        array_splice($writes, 50, 0, [['/types/ticket', $new]]);

        // WHEN
        $statuses = $this->server->writeAtOnce($writes, static function (): void {});

        // THEN
        self::assertSame([201 => 600, 200 => 1], array_count_values($statuses));
        // The profile shows the new fields too, and the answer says so.
        self::assertSame([200, 204], [$statuses[50], $this->server->answer('PUT', '/types/ticket', $new)[0]]);

        foreach (['data_ticket_v1', 'data_ticket_v1_place'] as $table) {
            self::assertEquals(600, $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
        }

        self::assertStringContainsString('"version":"1.1"', $this->server->answer('GET', '/types/ticket', token: $token)[1]);
    }

    public function testAWorkerNeverMixesUpWhoReadsNorWritesDownWithWhat(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'points', 'kind' => 'integer', 'filterable' => true]]);

        foreach ([1, 2] as $number) {
            $this->write($this->connection, 'ticket', $number, \sprintf('{"points": %d}', $number));
        }

        $tokens = array_map(fn(int $points): string => $this->access()->token('reader', ['ticket' => ['filter' => 'points == given.points', 'classifications' => ['public' => 'show']]], ['points' => $points]), [1 => 1, 2 => 2]);
        $this->server = new RunningServer('http.pool.num_workers=1');
        $statuses = [];

        // WHEN
        foreach ([1, 2, null, 1, 2] as $who) {
            foreach ([1, 2] as $number) {
                $statuses[] = $this->server->answer('GET', '/objects/ticket/' . self::id($number), token: $who === null ? null : $tokens[$who])[0];
            }
        }

        $statuses[] = $this->server->answer('GET', '/files/ticket/' . self::id(1) . '?access_token=' . $tokens[1])[0];
        $this->server->stop();

        // THEN
        self::assertSame([200, 404, 404, 200, 401, 401, 200, 404, 404, 200, 401], $statuses);
        self::assertStringNotContainsString($tokens[1], $this->server->log());
        self::assertStringNotContainsString('access_token', $this->server->log());
    }

    /** SQLite has no connection to lose, and answers all the same. */
    public function testAWorkerOutlivesItsConnectionToTheDatabase(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $token = $this->token('nothing');
        $before = $this->server->answer('GET', '/types', token: $token);
        $platform = $this->connection->getDatabasePlatform();

        // WHEN
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()');
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            /** @var list<int|numeric-string> $others */
            $others = $this->connection->fetchFirstColumn('SELECT id FROM information_schema.processlist WHERE id <> CONNECTION_ID()');

            foreach ($others as $id) {
                $this->connection->executeStatement(\sprintf('KILL %d', $id));
            }
        }

        // THEN
        self::assertSame(200, $before[0]);
        self::assertSame($before, $this->server->answer('GET', '/types', token: $token));
        self::assertSame($worker, $this->server->workers());
    }

    private static function json(TypeDefinition $definition): string
    {
        return new TypeDefinitionParser()->write($definition);
    }

    /**
     * @param list<array{0: non-empty-string, 1: string, 2?: string}> $requests
     *
     * @return list<array{int, string}>
     */
    private function answers(array $requests, string $token): array
    {
        $server = $this->server ?? self::fail('There is no server.');

        return array_map(static fn(array $request): array => $server->answer($request[0], $request[1], $request[2] ?? null, token: $token), $requests);
    }

    /** @return string a token that shows everything of these types */
    private function token(string ...$types): string
    {
        return $this->access()->token('everything', array_fill_keys($types, ['classifications' => ['public' => 'show']]));
    }

    private function access(): StoredAccess
    {
        return StoredAccess::in(self::getContainer());
    }
}
