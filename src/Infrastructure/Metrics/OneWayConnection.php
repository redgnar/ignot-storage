<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

/** The client of the library waits for every answer, without a limit. This one waits for none, and loses what it cannot send at once. */
final class OneWayConnection
{
    /** In seconds. Long enough for a server that is away to cost nothing. */
    private const int PAUSE = 10;

    /** In microseconds, and only for the connection. */
    private const int PATIENCE = 5_000;

    private const int ANSWERS = 65_536;

    private ?\Socket $socket = null;

    private float $pausedUntil = 0;

    /** @param string $address as RoadRunner writes it, tcp://host:port or unix://path, or empty when there is none */
    public function __construct(private readonly string $address) {}

    public function isThere(): bool
    {
        return $this->address !== '' && microtime(true) >= $this->pausedUntil;
    }

    /** @return bool whether it was handed over, which says nothing about whether it was understood */
    public function send(string $bytes): bool
    {
        if (!$this->isThere()) {
            return false;
        }

        $this->forgetAnswers();
        $this->socket ??= $this->connect();

        // A part of a message would spoil every later one.
        if ($this->socket !== null && @socket_send($this->socket, $bytes, \strlen($bytes), 0) === \strlen($bytes)) {
            return true;
        }

        $this->socket = null;
        $this->pausedUntil = microtime(true) + self::PAUSE;

        return false;
    }

    /** Unread, they would fill the connection until the other side cannot write any more. */
    private function forgetAnswers(): void
    {
        if ($this->socket === null) {
            return;
        }

        $read = @socket_recv($this->socket, $answers, self::ANSWERS, 0);

        // Nothing to read is an error, and 0 is the end.
        if ($read === 0 || ($read === false && socket_last_error($this->socket) !== \SOCKET_EAGAIN)) {
            $this->socket = null;
        }
    }

    private function connect(): ?\Socket
    {
        $parts = parse_url($this->address);
        $isUnix = str_starts_with($this->address, 'unix://');
        $socket = @socket_create($isUnix ? \AF_UNIX : \AF_INET, \SOCK_STREAM, 0);

        if ($socket === false || ($parts === false && !$isUnix)) {
            return null;
        }

        socket_set_option($socket, \SOL_SOCKET, \SO_SNDTIMEO, ['sec' => 0, 'usec' => self::PATIENCE]);
        $isConnected = $isUnix
            ? @socket_connect($socket, substr($this->address, \strlen('unix://')))
            : @socket_connect($socket, $parts['host'] ?? '', $parts['port'] ?? 0);

        // From here on a server that does not read is as good as none.
        return $isConnected && socket_set_nonblock($socket) ? $socket : null;
    }
}
