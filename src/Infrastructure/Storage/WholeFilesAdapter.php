<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use League\Flysystem\Config;
use League\Flysystem\Local\LocalFilesystemAdapter;

/** A directory in which a file is there in whole or not at all, also when a write breaks off. */
final class WholeFilesAdapter extends LocalFilesystemAdapter
{
    private const string UNFINISHED = '.unfinished';

    public function __construct(private readonly string $root)
    {
        parent::__construct($root);
    }

    /** @param resource $contents */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $unfinished = self::unfinished($path) . bin2hex(random_bytes(8));

        try {
            parent::writeStream($unfinished, $contents, $config);
            $this->move($unfinished, $path, $config);
        } finally {
            parent::delete($unfinished);
        }
    }

    /** Also what a write left behind when its process was killed. */
    public function delete(string $path): void
    {
        parent::delete($path);
        $directory = $this->root . '/' . self::UNFINISHED;

        // They have a directory of their own because it is short, however many files there are.
        foreach (is_dir($directory) ? new \FilesystemIterator($directory) : [] as $file) {
            if ($file instanceof \SplFileInfo && str_starts_with(self::UNFINISHED . '/' . $file->getFilename(), self::unfinished($path))) {
                parent::delete(self::UNFINISHED . '/' . $file->getFilename());
            }
        }
    }

    private static function unfinished(string $path): string
    {
        return self::UNFINISHED . '/' . strtr($path, '/', '.') . '.';
    }
}
