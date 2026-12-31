<?php

declare(strict_types=1);

namespace App\Application\Files;

/** The bytes of a stored file, read once and in parts. */
final readonly class FileContent
{
    /** @param resource $stream */
    public function __construct(public mixed $stream) {}
}
