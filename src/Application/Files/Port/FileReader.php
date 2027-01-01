<?php

declare(strict_types=1);

namespace App\Application\Files\Port;

use App\Application\Access\VisibleType;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Types\Type;

interface FileReader
{
    /** Waits for nobody who changes it. Where only some objects are visible, also null for a file of none of them, as for one in a field that is not shown. */
    public function find(VisibleType $type, FileId $id): ?StoredFile;

    /** In the order of their ids. */
    public function page(Type $type, ?FileId $after, int $limit): StoredFiles;
}
