<?php

declare(strict_types=1);

namespace App\Tests;

/** Stands in for the address where RoadRunner takes measurements. It answers nothing by itself. */
final readonly class ListeningSocket
{
    public string $address;

    private \Socket $socket;

    public function __construct()
    {
        $socket = socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP);
        $host = '';
        $port = 0;

        if ($socket === false || !socket_bind($socket, '127.0.0.1') || !socket_listen($socket) || !socket_getsockname($socket, $host, $port) || !\is_int($port)) {
            throw new \LogicException('Nobody can listen here.');
        }

        $this->socket = $socket;
        $this->address = \sprintf('tcp://127.0.0.1:%d', $port);
    }

    public function accept(): \Socket
    {
        $other = socket_accept($this->socket);

        return $other === false ? throw new \LogicException('Nobody came.') : $other;
    }
}
