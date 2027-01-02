<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MeasuredWrite;
use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\RouteName;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;
use App\Infrastructure\Metrics\OneWayConnection;
use App\Infrastructure\Metrics\RoadRunnerMetrics;
use App\Tests\ListeningSocket;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** What is sent, what .rr.yaml declares and what docs/architecture.md says are the same. */
final class DocumentedMetricsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheDocumentListsEveryMetricWithItsLabels(): void
    {
        // GIVEN
        preg_match_all('/^\| `(storage_\w+)` \|([^|]*)\|/m', (string) file_get_contents(self::ROOT . '/docs/architecture.md'), $rows, \PREG_SET_ORDER);
        $documented = [];

        foreach ($rows as [, $name, $labels]) {
            preg_match_all('/`(\w+)`/', $labels, $found);
            $documented[$name] = $found[1];
        }

        // THEN
        self::assertNotEmpty($documented);
        self::assertSame(array_map(static fn(array $one): array => $one['labels'] ?? [], self::declared()), $documented);
    }

    public function testEveryDeclaredMetricIsSentWithAValueForEachLabel(): void
    {
        // GIVEN
        $server = new ListeningSocket();
        $metrics = new RoadRunnerMetrics(new OneWayConnection($server->address));
        $type = new TypeName('contract');

        // WHEN
        $metrics->request(new MeasuredRequest(RouteName::of('write_object'), $type, 204, 0.5, 2, 0.25, 1, new MeasuredWrite(0.1, 2, 1)));
        $metrics->migration(new MigrationMeasure($type, MigrationState::Copying, 9, 3, 1));
        $metrics->filesToRemove($type, 4);
        $metrics->upkeepMeasured(new \DateTimeImmutable('@1800000000'));

        // THEN
        preg_match_all('/metrics\.(Add|Observe|Set)(\{.*?\})(?!\})/', (string) socket_read($server->accept(), 65_536), $sent, \PREG_SET_ORDER);
        $methods = ['counter' => 'Add', 'histogram' => 'Observe', 'gauge' => 'Set'];
        $values = [];

        foreach ($sent as [, $method, $json]) {
            /** @var array{name: string, value: float|int, labels: list<string>} $message */
            $message = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $declared = self::declared()[$message['name']] ?? self::fail($message['name'] . ' is not declared.');
            self::assertSame($methods[$declared['type']], $method);
            self::assertCount(\count($declared['labels'] ?? []), $message['labels']);
            $values[$message['name']][implode(',', $message['labels'])] = $message['value'];
        }

        self::assertEquals([
            'storage_request_duration_seconds' => ['write_object,contract,204' => 0.5],
            'storage_database_seconds_total' => ['write_object,contract' => 0.25],
            'storage_database_queries_total' => ['write_object,contract' => 2],
            'storage_request_objects' => ['write_object,contract' => 1],
            'storage_write_lock_seconds' => ['contract' => 0.1],
            'storage_write_repeats_total' => ['contract' => 2],
            'storage_writes_abandoned_total' => ['contract' => 1],
            'storage_migration_objects' => ['contract,left' => 5, 'contract,copied' => 3, 'contract,failed' => 1],
            'storage_migration_state' => ['contract,waiting' => 0, 'contract,copying' => 1, 'contract,completing' => 0, 'contract,blocked' => 0],
            'storage_files_to_remove' => ['contract' => 4],
            'storage_upkeep_measured_timestamp_seconds' => ['' => 1_800_000_000],
        ], $values);
        self::assertSame(array_keys(self::declared()), array_keys($values));
    }

    public function testOnlyThisMachineReachesWhatRoadRunnerShowsUnlessSomebodyOpensIt(): void
    {
        // GIVEN
        /** @var array{metrics: array{address: string}, status: array{address: string}, rpc: array{listen: string}} $server */
        $server = Yaml::parseFile(self::ROOT . '/.rr.yaml');
        /** @var array{services: array<string, array{ports?: list<string>}>} $compose */
        $compose = Yaml::parseFile(self::ROOT . '/docker-compose.yml');
        $published = array_merge(...array_map(static fn(array $service): array => $service['ports'] ?? [], array_values($compose['services'])));

        // THEN
        self::assertSame('${METRICS_ADDRESS:-127.0.0.1:9180}', $server['metrics']['address']);
        self::assertSame('${HEALTH_ADDRESS:-127.0.0.1:2114}', $server['status']['address']);
        self::assertSame('${RPC_ADDRESS:-tcp://127.0.0.1:6001}', $server['rpc']['listen']);
        self::assertSame(['127.0.0.1:${METRICS_PORT:-9180}:9180'], array_values(array_filter($published, static fn(string $port): bool => str_ends_with($port, ':9180'))));
        self::assertSame([], array_filter($published, static fn(string $port): bool => str_ends_with($port, ':6001')));
    }

    /** @return array<string, array{type: string, labels?: list<string>}> */
    private static function declared(): array
    {
        /** @var array{metrics: array{collect: array<string, array{type: string, labels?: list<string>}>}} $server */
        $server = Yaml::parseFile(self::ROOT . '/.rr.yaml');

        return $server['metrics']['collect'];
    }
}
