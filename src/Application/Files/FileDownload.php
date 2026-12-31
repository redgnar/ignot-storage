<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\FileFacts;

final readonly class FileDownload
{
    /** @param \Closure(): FileContent $open */
    public function __construct(public FileFacts $facts, private \Closure $open) {}

    /** Asks the storage, which who knows the file already does not need. */
    public function open(): FileContent
    {
        return ($this->open)();
    }
}
