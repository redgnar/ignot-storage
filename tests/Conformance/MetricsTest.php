<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Metrics\DbalUpkeepReader;
use App\Infrastructure\Metrics\MeasuredWriteTransaction;
use App\Infrastructure\Metrics\MeasuringMiddleware;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use App\Infrastructure\Persistence\TypeTableNames;
use App\Tests\ListeningSocket;
use App\Tests\StoredAccess;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Process\Process;

/** What RoadRunner shows of the requests its workers answered, on every database. */
final class MetricsTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testRequestsAreShownByRouteTypeAndStatusAndNothingElseOfThem(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50, 'filterable' => true]]);
        $this->define('broken', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $this->connection->executeStatement('DROP TABLE data_broken_v1');
        $this->differences = ['Missing table data_broken_v1'];
        $token = StoredAccess::in(self::getContainer())->token('secret_profile', ['ticket' => ['filter' => 'title != given.hidden', 'classifications' => ['public' => 'show']]], ['hidden' => 'secretvalue']);
        $this->server = new RunningServer('http.pool.num_workers=1');
        $object = '/objects/ticket/' . self::id(1);

        // WHEN
        $statuses = [
            $this->server->answer('PUT', $object, '{"title": "secretvalue2"}', 'secretcaller')[0],
            $this->server->answer('GET', $object, token: $token)[0],
            $this->server->answer('GET', '/objects/ticket?filter=' . rawurlencode("title == 'secretvalue3'"), token: $token)[0],
            $this->server->answer('GET', '/objects/secrettype', token: $token)[0],
            $this->server->answer('GET', '/secretaddress')[0],
            $this->server->answer('GET', '/metrics')[0],
            $this->server->answer('GET', '/types/broken/lookups')[0],
            $this->server->answer('PUT', '/objects/broken/' . self::id(1), '{}')[0],
            $this->server->answer('GET', '/health')[0],
        ];
        $metrics = $this->shown('storage_request_duration_seconds_count{route="health",status="200",type=""}');

        // THEN
        self::assertSame([201, 200, 200, 404, 404, 404, 405, 500, 200], $statuses);

        foreach ([
            'storage_request_duration_seconds_count{route="write_object",status="201",type="ticket"} 1',
            'storage_request_duration_seconds_count{route="get_object",status="200",type="ticket"} 1',
            'storage_request_duration_seconds_count{route="list_objects",status="200",type="ticket"} 1',
            'storage_request_duration_seconds_count{route="list_objects",status="404",type=""} 1',
            'storage_request_duration_seconds_count{route="",status="404",type=""} 2',
            'storage_request_duration_seconds_count{route="",status="405",type=""} 1',
            'storage_request_duration_seconds_count{route="write_object",status="500",type="broken"} 1',
            'storage_request_objects_sum{route="list_objects",type="ticket"} 0',
            'storage_request_objects_sum{route="write_object",type="ticket"} 1',
            'storage_write_lock_seconds_count{type="ticket"} 1',
        ] as $line) {
            self::assertStringContainsString($line, $metrics);
        }

        self::assertMatchesRegularExpression('/^storage_database_queries_total\{route="get_object",type="ticket"\} [1-9]/m', $metrics);
        self::assertMatchesRegularExpression('/^storage_database_seconds_total\{route="get_object",type="ticket"\} \S*[1-9]/m', $metrics);
        preg_match_all('/`(rr_http_\w+)`/', (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/architecture.md'), $ofTheServer);
        self::assertNotEmpty($ofTheServer[1]);

        foreach ($ofTheServer[1] as $name) {
            self::assertMatchesRegularExpression(\sprintf('/^%s(_bucket)?[ {]/m', $name), $metrics);
        }

        // What the failed one before it had asked the database.
        self::assertStringNotContainsString('storage_database_queries_total{route="health"', $metrics);
        self::assertStringNotContainsString('secret', $metrics);
        self::assertStringNotContainsString(self::id(1), $metrics);
        self::assertStringNotContainsString($token, $metrics);
    }

    public function testAWorkerGoesOnWithoutAServerForMetrics(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $silent = new ListeningSocket();

        foreach (['tcp://127.0.0.1:1', $silent->address] as $address) {
            $server = $this->server = new RunningServer('http.pool.num_workers=1', \sprintf('server.command=env RR_RPC=%s php -d memory_limit=256M public/index.php', $address));
            $workers = $server->workers();

            // WHEN
            $statuses = array_map(static fn(int $number): int => $server->answer('PUT', '/objects/ticket/' . self::id($number), '{"title": "a"}')[0], range(1, 20));

            // THEN
            self::assertSame([], array_diff($statuses, [201, 204]));
            self::assertSame($workers, $server->workers());
            $server->stop();
        }
    }

    public function testAWriteThatWaitsForAnotherAndGivesUpIsMeasured(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $this->write($this->connection, 'ticket', 1, '{"title": "a"}');
        $measures = new RequestMeasures();
        $other = DriverManager::getConnection($this->connection->getParams(), new Configuration()->setMiddlewares([new MeasuringMiddleware($measures)]));
        $type = $this->type('ticket');
        $transaction = new MeasuredWriteTransaction(new DbalWriteTransaction($other, 1), $measures);
        $measures->begin();

        // WHEN
        new DbalWriteTransaction($this->connection)->run(function () use ($transaction, $type, $other): void {
            self::repository($this->connection)->find($type, new ObjectId(self::id(1)));
            self::refused($transaction, static fn() => self::repository($other)->find($type, new ObjectId(self::id(1))), $type->definition->name);
        }, $type->definition->name);

        // THEN
        $measured = $measures->finish(RouteName::none(), null, 503)->write;
        $other->close();
        self::assertNotNull($measured);
        self::assertSame([0, 1], [$measured->repeats, $measured->abandoned]);
        self::assertGreaterThan(0.9, $measured->secondsAtLocks);
    }

    /** What every write of a type waits for, however its SQL is written. */
    public function testAWriteOfSeveralTypesIsOfNoneAndCountsWhatChanged(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]], versioned: true);
        $this->define('note', [['name' => 'ticket', 'kind' => 'reference', 'to' => 'ticket', 'required' => true, 'on_delete' => 'cascade']], versioned: true);
        $this->server = new RunningServer('http.pool.num_workers=1');
        $writes = \sprintf('{"writes": [{"put": {"type": "ticket", "id": "%s", "content": {"title": "a"}}}, {"put": {"type": "note", "id": "%s", "content": {"ticket": "%1$s"}}}, {"put": {"type": "note", "id": "%s", "content": {"ticket": "%1$s"}}}]}', self::id(1), self::id(2), self::id(3));

        // WHEN
        $statuses = [
            $this->server->answer('POST', '/writes', $writes)[0],
            $this->server->answer('POST', '/writes', $writes)[0],
            $this->server->answer('DELETE', '/objects/ticket/' . self::id(1))[0],
            $this->server->answer('POST', '/objects/ticket/' . self::id(1) . '/revisions/1/restore?with=deleted')[0],
        ];
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE types SET last_change = last_change');
        $statuses[] = $this->server->answer('POST', '/writes', str_replace('"a"', '"b"', $writes))[0];
        $this->connection->rollBack();
        $metrics = $this->shown('storage_request_duration_seconds_count{route="write_objects",status="503",type=""} 1');

        // THEN
        self::assertSame([200, 200, 204, 200, 503], $statuses);

        foreach ([
            'storage_request_duration_seconds_count{route="write_objects",status="200",type=""} 2',
            // The second one changed nothing, and the last one was given up.
            'storage_request_objects_sum{route="write_objects",type=""} 3',
            'storage_request_objects_count{route="write_objects",type=""} 1',
            'storage_request_objects_sum{route="delete_object",type="ticket"} 3',
            'storage_request_objects_sum{route="restore_revision",type="ticket"} 3',
            'storage_write_lock_seconds_count{type=""} 3',
            'storage_write_lock_seconds_count{type="ticket"} 2',
            'storage_writes_abandoned_total{type=""} 1',
        ] as $line) {
            self::assertStringContainsString($line . "\n", $metrics . "\n");
        }

        self::assertSame(1, preg_match('/^storage_write_lock_seconds_sum\{type=""\} (\S+)$/m', $metrics, $waited));
        self::assertGreaterThan(4, (float) $waited[1]);
    }

    public function testWaitingForTheWritesOfOtherObjectsIsMeasured(): void
    {
        // GIVEN
        $type = $this->define('ticket', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $measures = new RequestMeasures();
        $other = DriverManager::getConnection($this->connection->getParams(), new Configuration()->setMiddlewares([new MeasuringMiddleware($measures)]));
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE types SET last_change = last_change WHERE id = ?', [$type->id->value]);
        $measures->begin();

        // WHEN
        try {
            $this->write($other, 'ticket', 1, '{"title": "a"}');
            self::fail('Somebody else has the lock.');
        } catch (WriteInterrupted) {
            $measures->write(0, true);
        } finally {
            $this->connection->rollBack();
            $other->close();
        }

        // THEN
        self::assertGreaterThan(0.9, $measures->finish(RouteName::none(), null, 503)->write->secondsAtLocks ?? 0);
    }

    public function testTheUpkeepIsMeasuredAgainWhenItsProcessDied(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1', 'service.upkeep_metrics.command=php bin/console app:metrics:upkeep --every=1', 'service.upkeep_metrics.restart_sec=1');
        $this->shown('storage_upkeep_measured_timestamp_seconds 1');
        $first = self::upkeep();

        // WHEN
        new Process(['kill', '-9', (string) $first])->mustRun();
        $until = microtime(true) + 20;

        do {
            usleep(50_000);
            $second = self::upkeep();
        } while (($second === null || $second === $first) && microtime(true) < $until);

        // THEN
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first, $second);
    }

    public function testTheUpkeepShowsMigrationsAndFiles(): void
    {
        // GIVEN
        $this->define('ticket', [['name' => 'scan', 'kind' => 'file']]);
        $this->define('note', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $now = new \DateTimeImmutable();
        $row = ['field' => 'scan', 'name' => 'a', 'media_type' => 'a/b', 'size' => 1, 'sha256' => str_repeat('0', 64), 'created_by' => 'anna', 'created_at' => $now->format('Y-m-d H:i:s')];

        foreach ([1 => ['state' => 'removing'], 2 => ['state' => 'stored'], 3 => ['state' => 'stored', 'created_at' => $now->modify('-2 days')->format('Y-m-d H:i:s')]] as $number => $file) {
            $this->connection->insert(TypeTableNames::files(new TypeName('ticket')), ['id' => self::id($number)] + $file + $row);
        }

        $upkeep = new DbalUpkeepReader($this->connection);

        // THEN
        self::assertSame(2, $upkeep->filesToRemove($this->type('ticket'), $now->modify('-1 day')));
        self::assertSame([], iterator_to_array($upkeep->migrations()));

        // WHEN
        foreach ([8 => ['abandoned', 5, 5, 0], 9 => ['copying', 10, 3, 1]] as $number => [$state, $total, $copied, $failed]) {
            $this->connection->insert('migration_jobs', ['id' => self::id($number), 'type_id' => $this->type('note')->id->value, 'request' => '{}', 'from_major' => 1, 'from_minor' => 0, 'state' => $state, 'total' => $total, 'copied' => $copied, 'failed' => $failed, 'emptied' => '{}', 'watched' => '{}', 'has_tables' => false, 'is_begun' => false, 'created_at' => $now->format('Y-m-d H:i:s')], ['has_tables' => Types::BOOLEAN, 'is_begun' => Types::BOOLEAN]);
        }

        // THEN
        self::assertEquals([new MigrationMeasure(new TypeName('note'), MigrationState::Copying, 10, 3, 1)], iterator_to_array($upkeep->migrations()));

        // WHEN
        $this->server = new RunningServer('http.pool.num_workers=1', 'service.upkeep_metrics.command=php bin/console app:metrics:upkeep --every=1');
        $metrics = $this->shown('storage_upkeep_measured_timestamp_seconds 1');

        // THEN
        foreach ([
            'storage_files_to_remove{type="ticket"} 2',
            'storage_migration_objects{progress="left",type="note"} 6',
            'storage_migration_objects{progress="copied",type="note"} 3',
            'storage_migration_objects{progress="failed",type="note"} 1',
            'storage_migration_state{state="copying",type="note"} 1',
            'storage_migration_state{state="waiting",type="note"} 0',
        ] as $line) {
            self::assertStringContainsString($line, $metrics);
        }

        // WHEN
        $this->connection->executeStatement("UPDATE migration_jobs SET state = 'switched'");

        // THEN
        self::assertStringContainsString('storage_migration_state{state="copying",type="note"} 0', $this->shown('storage_migration_objects{progress="copied",type="note"} 0'));
    }

    /** @return int|null the id of its process */
    private static function upkeep(): ?int
    {
        $files = glob('/proc/[0-9]*/cmdline');

        foreach ($files === false ? [] : $files as $file) {
            if (str_starts_with((string) @file_get_contents($file), "php\0bin/console\0app:metrics:upkeep")) {
                return (int) explode('/', $file)[2];
            }
        }

        return null;
    }

    /** What a worker measured arrives a moment after its answer. */
    private function shown(string $line): string
    {
        $until = microtime(true) + 20;

        do {
            usleep(50_000);
            $metrics = $this->server?->metrics() ?? '';
        } while (!str_contains($metrics, $line) && microtime(true) < $until);

        self::assertStringContainsString($line, $metrics);

        return $metrics;
    }

    private static function refused(WriteTransaction $transaction, callable $work, TypeName $type): void
    {
        try {
            $transaction->run($work, $type);
            self::fail('Somebody else has the lock.');
        } catch (WriteInterrupted) {
        }
    }
}
