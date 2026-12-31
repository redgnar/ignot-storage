<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Application\Files\FileContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\FileStorage;
use App\Application\Files\StoragePlace;
use App\Domain\Files\FileId;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use League\Flysystem\FilesystemOperator;

final readonly class FlysystemFileStorage implements FileStorage
{
    public function __construct(private FilesystemOperator $files) {}

    public function put(TypeName $type, FileId $id, LocalFile $content): void
    {
        $bytes = fopen($content->path, 'r');

        if ($bytes === false) {
            throw new \RuntimeException('The uploaded file cannot be read.');
        }

        try {
            $this->files->writeStream(self::placeOf($type, $id), $bytes);
        } finally {
            fclose($bytes);
        }
    }

    public function read(TypeName $type, FileId $id): FileContent
    {
        return new FileContent($this->files->readStream(self::placeOf($type, $id)));
    }

    public function has(TypeName $type, FileId $id): bool
    {
        return $this->files->fileExists(self::placeOf($type, $id));
    }

    public function remove(TypeName $type, FileId $id): void
    {
        $this->files->delete(self::placeOf($type, $id));
    }

    /** @return \Generator<int, StoragePlace> */
    public function places(): \Generator
    {
        foreach ($this->files->listContents('', true) as $entry) {
            if ($entry->isFile()) {
                yield self::place($entry->path(), new \DateTimeImmutable('@' . ($entry->lastModified() ?? $this->files->lastModified($entry->path()))));
            }
        }
    }

    private static function place(string $path, \DateTimeImmutable $written): StoragePlace
    {
        try {
            [$name, $id] = explode('/', $path, 2) + [1 => ''];
            $type = new TypeName($name);
            $file = new FileId($id);

            // Written another way, such as in capitals, it is not where this storage would look.
            if (self::placeOf($type, $file) === $path) {
                return new StoragePlace($path, $written, $type, $file);
            }
        } catch (ValueNotValid|NameNotValid) {
        }

        return new StoragePlace($path, $written, null, null);
    }

    private static function placeOf(TypeName $type, FileId $id): string
    {
        return $type->value . '/' . $id->value;
    }
}
