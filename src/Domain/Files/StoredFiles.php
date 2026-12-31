<?php

declare(strict_types=1);

namespace App\Domain\Files;

final readonly class StoredFiles
{
    /** @var array<string, StoredFile> */
    private array $files;

    public function __construct(StoredFile ...$files)
    {
        $byId = [];

        foreach ($files as $file) {
            $byId[$file->id->value] = $file;
        }

        $this->files = $byId;
    }

    public function of(FileId $id): ?StoredFile
    {
        return $this->files[$id->value] ?? null;
    }
}
