<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use League\Flysystem\Config;
use League\Flysystem\Local\LocalFilesystemAdapter;

/** A directory in which a file is there in whole or not at all, also when a write breaks off. */
final class WholeFilesAdapter extends LocalFilesystemAdapter
{
    /** @param resource $contents */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $unfinished = \sprintf('%s.%s.part', $path, bin2hex(random_bytes(8)));

        try {
            parent::writeStream($unfinished, $contents, $config);
            $this->move($unfinished, $path, $config);
        } finally {
            $this->delete($unfinished);
        }
    }
}
