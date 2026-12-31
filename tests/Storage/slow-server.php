<?php

declare(strict_types=1);

// Takes one request at 1.5 MB a second, and answers it like S3.
$server = socket_create(\AF_INET, \SOCK_STREAM, \SOL_TCP);
\assert($server !== false);
// What a buffer holds would look like it was sent.
socket_set_option($server, \SOL_SOCKET, \SO_RCVBUF, 100_000);
socket_bind($server, '127.0.0.1');
socket_listen($server);
socket_getsockname($server, $address, $port);
\assert(\is_string($address) && \is_int($port));
echo $address . ':' . $port . "\n";

$client = socket_accept($server);
\assert($client !== false);
$request = '';
$length = null;

do {
    $bytes = (string) socket_read($client, 75_000);
    $request .= $bytes;
    $head = strpos($request, "\r\n\r\n");

    if ($head !== false && $length === null && preg_match('/^content-length: *(\d+)/mi', $request, $match) === 1) {
        $length = $head + 4 + (int) $match[1];
    }

    usleep(50_000);
} while ($bytes !== '' && ($length === null || \strlen($request) < $length));

socket_write($client, "HTTP/1.1 200 OK\r\nETag: \"a\"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
socket_close($client);
