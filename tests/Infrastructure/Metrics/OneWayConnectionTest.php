<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Metrics;

use App\Infrastructure\Metrics\OneWayConnection;
use App\Tests\ListeningSocket;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OneWayConnectionTest extends TestCase
{
    /** In seconds, for everything a test sends. A machine that is busy is no failure. */
    private const float AT_MOST = 0.5;

    private ListeningSocket $server;

    protected function setUp(): void
    {
        $this->server = new ListeningSocket();
    }

    public function testWhatIsSentArrivesOverOneConnection(): void
    {
        // GIVEN
        $connection = new OneWayConnection($this->server->address);

        // WHEN
        $isSent = [$connection->send('one,'), $connection->send('two')];

        // THEN
        self::assertSame([true, true], $isSent);
        self::assertSame('one,two', socket_read($this->server->accept(), 100));
    }

    public function testAnswersAreReadAndForgotten(): void
    {
        // GIVEN
        $connection = new OneWayConnection($this->server->address);
        $connection->send('x');
        $other = $this->server->accept();
        socket_set_nonblock($other);
        $answer = str_repeat('.', 30_000);
        $answered = 0;

        // WHEN
        for ($i = 0; $i < 1000; ++$i) {
            $answered += (int) @socket_write($other, $answer);
            self::assertTrue($connection->send('x'));
        }

        // THEN
        self::assertSame(1000 * \strlen($answer), $answered);
    }

    public function testAServerThatDoesNotReadHoldsNobodyUp(): void
    {
        // GIVEN
        $connection = new OneWayConnection($this->server->address);
        $megabyte = str_repeat('.', 1_048_576);
        $since = microtime(true);

        // WHEN
        $sent = array_filter(array_map(static fn(): bool => $connection->send($megabyte), range(1, 100)));

        // THEN
        self::assertLessThan(100, \count($sent));
        self::assertFalse($connection->isThere());
        self::assertLessThan(self::AT_MOST, microtime(true) - $since);
    }

    #[TestWith([''])]
    #[TestWith(['pipes'])]
    #[TestWith(['tcp://127.0.0.1:1'])]
    #[TestWith(['unix:///tmp/nobody-listens.sock'])]
    public function testWithoutAServerNothingIsSent(string $address): void
    {
        // GIVEN
        $connection = new OneWayConnection($address);
        $since = microtime(true);

        // WHEN
        $sent = array_filter(array_map(static fn(): bool => $connection->send('x'), range(1, 1000)));

        // THEN
        self::assertSame([], $sent);
        self::assertFalse($connection->isThere());
        self::assertLessThan(self::AT_MOST, microtime(true) - $since);
    }

    public function testAClosedConnectionIsOpenedAgain(): void
    {
        // GIVEN
        $connection = new OneWayConnection($this->server->address);
        $connection->send('one');
        socket_close($this->server->accept());

        // WHEN
        $isSent = $connection->send('two');

        // THEN
        self::assertTrue($isSent);
        self::assertSame('two', socket_read($this->server->accept(), 100));
    }
}
