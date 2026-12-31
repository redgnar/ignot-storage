<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Files\Exception\FileNotFound;
use App\Application\Files\Port\FileReader;
use App\Application\Files\Port\FileStorage;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

final readonly class DownloadFile
{
    public function __construct(private GetType $getType, private FileReader $files, private FileStorage $storage) {}

    /**
     * Also a file that only an earlier revision names.
     *
     * @throws TypeNotFound
     * @throws FileIsRemoved
     * @throws FileNotFound also for one that no object has yet
     */
    public function __invoke(TypeName $typeName, FileId $id): FileDownload
    {
        $type = ($this->getType)($typeName);
        $file = $type->definition->fields->haveFiles() ? $this->files->find($type, $id) : null;

        if ($file?->object === null) {
            throw FileNotFound::of($typeName, $id);
        }

        if ($file->isRemoved()) {
            throw FileIsRemoved::of($id);
        }

        return new FileDownload($file->facts, fn(): FileContent => $this->storage->read($typeName, $id));
    }
}
