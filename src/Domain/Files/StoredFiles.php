<?php

declare(strict_types=1);

namespace App\Domain\Files;

/** @implements \IteratorAggregate<int, StoredFile> */
final readonly class StoredFiles implements \Countable, \IteratorAggregate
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

    public function count(): int
    {
        return \count($this->files);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator(array_values($this->files));
    }
}
