<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Tests\Conformance\ObjectsConformanceTestCase;
use App\Tests\Conformance\RunningServer;
use App\UserInterface\Http\Objects\WriteObjectsRequestResolver;

/** As much as one request can write, through the service. Prints how long it takes and how long others wait for it meanwhile. */
final class ThousandWritesTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testOthersWaitNoLongerThanTheyCan(): void
    {
        // GIVEN
        $numbers = range(1, 1000);
        $this->define('unit', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]], versioned: true, audited: true);
        $this->define('contract', [
            ['name' => 'number', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
            ['name' => 'text', 'kind' => 'text', 'max_length' => 10_000],
            ['name' => 'points', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer']],
            ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true],
        ], versioned: true, audited: true);
        $this->define('ticket', [['name' => 'unit', 'kind' => 'reference', 'to' => 'unit']]);
        $put = static fn(int $number, int $round, int $values, int $length): string => \sprintf(
            '{"put": {"type": "contract", "id": "%s", "content": {"number": "%d", "text": "%s", "points": %d, "tags": [%s], "unit": "%s"}}}',
            self::id($number),
            $number,
            str_repeat('a', $length),
            $round,
            implode(',', array_fill(0, $values, $round)),
            self::id(1),
        );
        $all = static fn(int $round, int $values, int $length, int $count = 1000): string => '{"writes": [' . implode(', ', array_map(static fn(int $number): string => $put($number, $round, $values, $length), \array_slice($numbers, 0, $count))) . ']}';
        $this->server = new RunningServer();
        self::assertSame(201, $this->server->answer('PUT', '/objects/unit/' . self::id(1), '{"title": "a"}')[0]);
        $units = static fn(int $from, int $to): string => '{"writes": [' . implode(', ', array_map(static fn(int $number): string => \sprintf('{"put": {"type": "unit", "id": "%s", "content": {}}}, {"put": {"type": "ticket", "id": "%1$s", "content": {"unit": "%1$s"}}}', self::id($number)), range($from, $to))) . ']}';
        $gone = static fn(string $type, int ...$numbers): string => '{"writes": [' . implode(', ', array_map(static fn(int $number): string => \sprintf('{"delete": {"type": "%s", "id": "%s"}}', $type, self::id($number)), $numbers)) . ']}';
        self::assertSame(201, $this->server->answer('PUT', '/objects/unit/' . self::id(2), '{"title": "b"}')[0]);
        $requests = [
            'create, 2 values in a list' => $all(1, 2, 100),
            'change, 2 values in a list' => $all(2, 2, 100),
            'repeat' => $all(2, 2, 100),
            'change, 88 values in a list' => $all(3, 88, 100),
            'change, 88 values in a list, 4 MiB' => $all(4, 88, 3600),
            'delete' => $gone('contract', ...$numbers),
            'create again' => strtr($all(1, 2, 100, 999), ['"id": "0195c1a2-7b3e-7f10-9c44-0' => '"id": "0195c1a2-7b3e-7f10-9c44-1']),
            'delete one that takes 999 along' => $gone('unit', 1),
            'restore it with them' => '',
            'units with tickets' => $units(1001, 1500),
            'more of them' => $units(1501, 2000),
            'delete units that are kept' => $gone('unit', ...range(1001, 2000)),
        ];
        $waited = [];

        foreach ($requests as $name => $body) {
            // WHEN
            self::assertLessThanOrEqual(WriteObjectsRequestResolver::MAX_BYTES, \strlen($body));
            $start = microtime(true);
            $singles = [];
            $statuses = $this->server->writeAtOnce([[$body === '' ? '/objects/unit/' . self::id(1) . '/revisions/1/restore?with=deleted' : '/writes', $body, 'POST']], function () use ($start, &$singles): void {
                // Not before the request is there as a whole.
                if (microtime(true) - $start > 0.15) {
                    $begin = microtime(true);
                    $this->server?->answer('PUT', '/objects/contract/' . self::id(5000), \sprintf('{"number": "%d", "unit": "%s"}', \count($singles), self::id(2)));
                    $singles[] = microtime(true) - $begin;
                }
            });
            $waited[$name] = $singles === [] ? 0.0 : max($singles);
            fwrite(\STDERR, \sprintf("\n%-36s %5.0f KiB %6.2f s, %4d writes beside it, the longest took %5.2f s\n", $name, \strlen($body) / 1024, microtime(true) - $start, \count($singles), $waited[$name]));

            // THEN
            self::assertSame([$name === 'delete units that are kept' ? 409 : 200], $statuses, $name);
        }

        self::assertLessThan(2.0, max($waited));
    }
}
