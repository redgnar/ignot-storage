<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Domain\Files\FileId;
use App\Domain\Files\FileRepository;
use App\Domain\Files\StoredFile;
use App\Domain\Types\Type;

final class InMemoryFiles implements FileRepository
{
    /** @var array<string, StoredFile> */
    private array $files = [];

    public function find(Type $type, FileId $id): ?StoredFile
    {
        $file = $this->files[self::key($type, $id)] ?? null;

        return $file === null ? null : clone $file;
    }

    public function add(Type $type, StoredFile $file): void
    {
        $this->files[self::key($type, $file->id)] = clone $file;
    }

    public function save(Type $type, StoredFile $file): void
    {
        if (isset($this->files[self::key($type, $file->id)])) {
            $this->add($type, $file);
        }
    }

    private static function key(Type $type, FileId $id): string
    {
        return $type->definition->name->value . '/' . $id->value;
    }
}
