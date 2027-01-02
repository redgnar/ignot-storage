<?php

declare(strict_types=1);

namespace App\Tests\Memory;

use App\Tests\Conformance\ObjectsConformanceTestCase;
use App\Tests\Conformance\RunningServer;
use App\Tests\StoredAccess;

final class WorkerMemoryTest extends ObjectsConformanceTestCase
{
    private const int WARM = 2_500;

    private const int REQUESTS = 20_000;

    /** In MB. */
    private const float MOST = 4;

    private const int OBJECTS = 50;

    private const int NUMBERS = 12;

    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testNeitherAWorkerNorTheMeasuringGrowsWithWhatItHasDone(): void
    {
        // GIVEN
        $numbers = array_map(static fn(int $number): array => ['name' => 'n' . $number, 'kind' => 'integer', 'filterable' => true], range(1, self::NUMBERS));
        $fields = [['name' => 'title', 'kind' => 'text', 'max_length' => 50, 'filterable' => true, 'searchable' => true], ...$numbers];
        $this->define('contract', $fields, versioned: true);
        $field = ['classification' => 'public', 'description' => 'A field.'];
        $definition = json_encode(['name' => 'contract', 'description' => 'Changed %d times.', 'versioned' => true, 'fields' => array_map(static fn(array $one): array => $one + $field, $fields)], \JSON_THROW_ON_ERROR);

        for ($number = 1; $number <= self::OBJECTS; ++$number) {
            $this->write($this->connection, 'contract', $number, \sprintf('{"title": "Contract %d", "n1": %d}', $number, $number));
        }

        $token = StoredAccess::in(self::getContainer())->token('everything', ['contract' => ['classifications' => ['public' => 'show']]], end: '+1 day');
        $this->server = new RunningServer(
            'http.pool.num_workers=1',
            'server.command=env APP_ENV=prod APP_DEBUG=0 php -d memory_limit=256M public/index.php',
            'service.upkeep_metrics.command=env APP_ENV=prod APP_DEBUG=0 php bin/console app:metrics:upkeep --every=1',
        );
        $processes = ['worker' => $this->server->workers(), 'upkeep' => $this->server->processes('app:metrics:upkeep')];
        self::assertSame([1, 1], [\count($processes['worker']), \count($processes['upkeep'])]);
        $sizes = [];
        $wrong = [];

        // WHEN
        for ($request = 0; $request <= self::REQUESTS; ++$request) {
            if (\in_array($request, [0, self::WARM, intdiv(self::REQUESTS, 2), self::REQUESTS], true)) {
                $sizes[$request] = array_map(static fn(array $ids): float => self::megabytes($ids[0]), $processes);
                fwrite(\STDERR, \sprintf("After %d requests: worker %.1f MB, upkeep %.1f MB\n", $request, $sizes[$request]['worker'], $sizes[$request]['upkeep']));
            }

            [$expected, $method, $address, $body, $hasToken] = self::request($request, $definition);
            [$status] = $this->server->answer($method, $address, $body, token: $hasToken ? $token : null);

            if ($status !== $expected) {
                $wrong[] = \sprintf('%s %s: %d', $method, $address, $status);
            }
        }

        // THEN
        self::assertSame([], \array_slice($wrong, 0, 5));
        self::assertSame($processes, ['worker' => $this->server->workers(), 'upkeep' => $this->server->processes('app:metrics:upkeep')], 'They are still the same processes.');
        self::assertLessThan(self::MOST, $sizes[self::REQUESTS]['worker'] - $sizes[self::WARM]['worker']);
        self::assertLessThan(self::MOST, $sizes[self::REQUESTS]['upkeep'] - $sizes[self::WARM]['upkeep']);
    }

    /** @return array{int, non-empty-string, string, string|null, bool} the status it should get, the request, and whether it has a token */
    private static function request(int $number, string $definition): array
    {
        $round = intdiv($number, 15);
        $object = '/objects/contract/' . self::id($round % self::OBJECTS + 1);

        return match ($number % 15) {
            0 => [200, 'GET', $object, null, true],
            1 => [200, 'GET', '/objects/contract?sort=-title&filter=' . rawurlencode(\sprintf('n1 > %d', $round)), null, true],
            2, 3, 4 => [200, 'GET', '/objects/contract?' . self::newShape($number), null, true],
            5 => [204, 'PUT', $object, \sprintf('{"title": "Changed %d", "n1": %d}', $round, $round), false],
            6 => [200, 'GET', $object . '/revisions', null, true],
            7 => [200, 'GET', $object . '/revisions/1', null, true],
            8 => [400, 'GET', '/objects/contract?filter=' . rawurlencode(\sprintf('nothing%d == 1', $round)), null, true],
            9 => [401, 'GET', $object, null, false],
            10 => $round % 2 === 0 ? [404, 'GET', '/objects/missing' . $round, null, true] : [404, 'GET', '/nowhere/' . $round, null, true],
            11 => [200, 'POST', '/writes', \sprintf('{"writes": [{"put": {"type": "contract", "id": "%s", "content": {"title": "Written %d"}}}, {"put": {"type": "contract", "id": "%s", "content": {"n2": %2$d}}}]}', self::id($round % self::OBJECTS + 1), $round, self::id(($round + 1) % self::OBJECTS + 1)), false],
            12 => [200, 'GET', '/objects/contract?filter=' . rawurlencode(\sprintf('title contains "%d"', $round)), null, true],
            // Its text is another one each time, and a worker keeps what it has read of the last ones.
            13 => [204, 'PUT', '/types/contract', \sprintf($definition, $round), false],
            default => [422, 'PUT', $object, \sprintf('{"title": %d, "other%1$d": 1}', $round), false],
        };
    }

    /** What is compared and sorted by is different for every number. */
    private static function newShape(int $number): string
    {
        $take = static function (int $of) use (&$number): int {
            $one = $number % $of;
            $number = intdiv($number, $of);

            return $one;
        };
        $comparisons = ['==', '<', '>', '!='];

        return \sprintf(
            'filter=%s&sort=%sn%d',
            rawurlencode(\sprintf('n%d %s 1 and title %s "a"', $take(self::NUMBERS) + 1, $comparisons[$take(4)], $comparisons[$take(4)])),
            $take(2) === 0 ? '' : '-',
            $take(self::NUMBERS) + 1,
        );
    }

    private static function megabytes(int $process): float
    {
        preg_match('/^VmRSS:\s+(\d+) kB$/m', (string) file_get_contents(\sprintf('/proc/%d/status', $process)), $found);

        return (int) ($found[1] ?? self::fail('The process is gone.')) / 1024;
    }
}
