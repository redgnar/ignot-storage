<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\StoredFile;
use App\Domain\Types\TypeName;

final readonly class PurgedFile
{
    /** @param \RuntimeException|null $failure why it is still there; the next purge tries again */
    public function __construct(public TypeName $type, public StoredFile $file, public ?\RuntimeException $failure) {}

    /** Whether no object had named it in time. */
    public function isAbandoned(): bool
    {
        return $this->file->object === null;
    }
}
