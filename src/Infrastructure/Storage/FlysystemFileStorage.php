<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Application\Files\FileContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\FileStorage;
use App\Domain\Files\FileId;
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

    private static function placeOf(TypeName $type, FileId $id): string
    {
        return $type->value . '/' . $id->value;
    }
}
