<?php

declare(strict_types=1);

namespace App\Application\Files\Port;

use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
use App\Domain\Types\Type;

interface FileReader
{
    /** Waits for nobody who changes it. */
    public function find(Type $type, FileId $id): ?StoredFile;
}
