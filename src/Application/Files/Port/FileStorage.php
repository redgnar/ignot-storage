<?php

declare(strict_types=1);

namespace App\Application\Files\Port;

use App\Application\Files\FileContent;
use App\Application\Files\LocalFile;
use App\Application\Files\StoragePlace;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

/** The bytes of files, and nothing else about them. */
interface FileStorage
{
    /** What is already there is replaced. */
    public function put(TypeName $type, FileId $id, LocalFile $content): void;

    /** It fails when they are not there. */
    public function read(TypeName $type, FileId $id): FileContent;

    public function has(TypeName $type, FileId $id): bool;

    /** Bytes that are not there are removed already. */
    public function remove(TypeName $type, FileId $id): void;

    /** @return iterable<StoragePlace> everything there is, in no order */
    public function places(): iterable;
}
