<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

final class HealthTest extends ConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testAServerWhoseWorkersAreAllBusyIsAliveAndNotReady(): void
    {
        // GIVEN
        $server = $this->server = new RunningServer('http.pool.num_workers=4');
        $idle = self::both($server);

        // WHEN
        [$statuses, $busy] = self::heldBack($server, static fn(): array => self::both($server));

        // THEN
        self::assertSame([200, 200], $idle);
        self::assertSame([200, 503], $busy);
        self::assertSame([200, 200, 200, 200], $statuses);
        self::assertSame([200, 200], self::both($server));
    }

    public function testAServerThatIsStoppingIsAliveAnswersWhatItHasAndIsNotReady(): void
    {
        // GIVEN
        $server = $this->server = new RunningServer('http.pool.num_workers=4');

        // WHEN
        [$statuses, $stopping] = self::heldBack($server, static function () use ($server): array {
            $server->beginToStop();
            usleep(500_000);

            return self::both($server);
        });

        // THEN
        self::assertSame([200, 503], $stopping);
        self::assertSame([200, 200, 200, 200], $statuses);
    }

    public function testAWorkerThatDiesIsReplacedAndTheServerStaysAlive(): void
    {
        // GIVEN
        $server = $this->server = new RunningServer('http.pool.num_workers=4');
        $before = $server->workers();

        // WHEN
        posix_kill($before[0], \SIGKILL);
        $alive = [];
        $until = microtime(true) + 20;

        do {
            $alive[] = $server->status('health');
            $after = $server->workers();
        } while ((\count($after) < 4 || $after === $before) && microtime(true) < $until);

        // THEN
        self::assertSame([200], array_values(array_unique($alive)));
        self::assertCount(4, $after);
        self::assertCount(3, array_intersect($before, $after));
        self::assertSame(200, $server->status('ready'));
    }

    /**
     * Each worker gets a request and is kept from answering it.
     *
     * @param \Closure(): list<int> $look
     *
     * @return array{list<int>, list<int>} the statuses of the requests, and what was seen meanwhile
     */
    private static function heldBack(RunningServer $server, \Closure $look): array
    {
        $workers = $server->workers();
        array_map(static fn(int $worker): bool => posix_kill($worker, \SIGSTOP), $workers);
        $seen = [];
        $until = microtime(true) + 10;

        $statuses = $server->writeAtOnce(array_fill(0, 4, ['/health', '', 'GET']), static function () use ($server, $look, $workers, $until, &$seen): void {
            if ($seen === [] && ($server->status('ready') === 503 || microtime(true) > $until)) {
                $seen = $look();
                array_map(static fn(int $worker): bool => posix_kill($worker, \SIGCONT), $workers);
            }
        });

        return [$statuses, $seen];
    }

    /** @return list<int> */
    private static function both(RunningServer $server): array
    {
        return [$server->status('health'), $server->status('ready')];
    }
}
