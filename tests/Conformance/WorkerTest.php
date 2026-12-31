<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Types\Field\FileMaxSize;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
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
        $this->server = new RunningServer('http.pool.debug=true');
        $fresh = array_map(fn(array $request): array => $this->server->answer(...$request), $requests);
        $this->server->stop();

        // WHEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $forwards = array_map(fn(array $request): array => $this->server->answer(...$request), $requests);
        $backwards = array_map(fn(array $request): array => $this->server->answer(...$request), array_reverse($requests));

        // THEN
        self::assertSame([200, 200, 400, 500, 422, 200, 404, 200], array_column($fresh, 0));
        self::assertSame($fresh, $forwards);
        self::assertSame($fresh, array_reverse($backwards));
        self::assertCount(1, $worker);
        self::assertSame($worker, $this->server->workers());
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
            $download = $this->server->download('/files/ticket/' . self::id(1));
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
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $object = '/objects/ticket/' . self::id(1);
        $before = [$this->server->answer('PUT', $object, '{"a":"old"}')[0], $this->server->answer('PUT', $object, '{"a":"longer","b":1}')[0], $this->server->answer('GET', '/objects/ticket?filter=b%3E0')[0]];

        // WHEN
        $this->changeType(self::definitionOf('ticket', [['max_length' => 10] + $a, ['name' => 'b', 'kind' => 'integer', 'filterable' => true]], versioned: true));
        $written = $this->server->answer('PUT', $object, '{"a":"longer","b":1}')[0];
        [$found, $list] = $this->server->answer('GET', '/objects/ticket?filter=b%3E0');
        [, $revision] = $this->server->answer('GET', $object . '/revisions/1');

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
        $this->server = new RunningServer('http.pool.num_workers=4');
        $new = self::json(self::definitionOf('ticket', [['required' => false, 'filterable' => true] + $a, ['name' => 'b', 'kind' => 'integer', 'filterable' => true], ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'city', 'kind' => 'text']]]]));
        $writes = array_map(static fn(int $number): array => ['/objects/ticket/' . self::id($number), \sprintf('{"a":"%d"}', $number)], range(1, 600));
        array_splice($writes, 50, 0, [['/types/ticket', $new]]);

        // WHEN
        $statuses = $this->server->writeAtOnce($writes, static function (): void {});

        // THEN
        self::assertSame([201 => 600, 204 => 1], array_count_values($statuses));
        self::assertSame([204], array_values(array_unique([$statuses[50], $this->server->answer('PUT', '/types/ticket', $new)[0]])));

        foreach (['data_ticket_v1', 'data_ticket_v1_place'] as $table) {
            self::assertEquals(600, $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
        }

        self::assertStringContainsString('"version":"1.1"', $this->server->answer('GET', '/types/ticket')[1]);
    }

    /** SQLite has no connection to lose, and answers all the same. */
    public function testAWorkerOutlivesItsConnectionToTheDatabase(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $before = $this->server->answer('GET', '/types');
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
        self::assertSame($before, $this->server->answer('GET', '/types'));
        self::assertSame($worker, $this->server->workers());
    }

    private static function json(TypeDefinition $definition): string
    {
        return new TypeDefinitionParser()->write($definition);
    }
}
