<?php

declare(strict_types=1);

namespace App\Application\Files;

/** Where the bytes of an upload are while the request lasts. */
final readonly class LocalFile
{
    public function __construct(public string $path) {}
}
