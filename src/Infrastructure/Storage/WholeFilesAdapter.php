<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use League\Flysystem\Config;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;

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
            $this->flush($unfinished);
            $this->move($unfinished, $path, $config);
        } finally {
            parent::delete($unfinished);
        }
    }

    /** Also what a write left behind when its process was killed. */
    public function delete(string $path): void
    {
        $directory = $this->root . '/' . self::UNFINISHED;
        $holder = \dirname($this->root . '/' . $path);

        // Every write makes the first directory. Without it, or without the right to look, a file only seems to be gone.
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory) || (is_dir($holder) && !is_executable($holder))) {
            throw UnableToDeleteFile::atLocation($path, 'This is not the directory the files are written to, or it cannot be read.');
        }

        parent::delete($path);

        // They have a directory of their own because it is short, however many files there are.
        foreach (new \FilesystemIterator($directory) as $file) {
            if ($file instanceof \SplFileInfo && str_starts_with(self::UNFINISHED . '/' . $file->getFilename(), self::unfinished($path))) {
                parent::delete(self::UNFINISHED . '/' . $file->getFilename());
            }
        }
    }

    /** After a power failure a renamed file could be empty, and the database would call it stored. */
    private function flush(string $path): void
    {
        $file = fopen($this->root . '/' . $path, 'r');

        if ($file === false || !fsync($file)) {
            throw UnableToWriteFile::atLocation($path, 'It did not reach the disk.');
        }

        fclose($file);
    }

    private static function unfinished(string $path): string
    {
        return self::UNFINISHED . '/' . strtr($path, '/', '.') . '.';
    }
}
