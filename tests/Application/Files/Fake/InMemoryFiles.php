<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Files\Port\FileReader;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

final class InMemoryFiles implements FileReader, FileRepository
{
    /** @var array<string, StoredFile> */
    private array $files = [];

    public function find(Type $type, FileId $id): ?StoredFile
    {
        $file = $this->files[self::key($type, $id)] ?? null;

        return $file === null ? null : clone $file;
    }

    public function findAll(Type $type, FileIds $ids): StoredFiles
    {
        return new StoredFiles(...array_filter(array_map(fn(FileId $id): ?StoredFile => $this->find($type, $id), iterator_to_array($ids, false))));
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

    public function give(Type $type, FileIds $ids, ObjectId $object): void
    {
        foreach ($ids as $id) {
            $this->files[self::key($type, $id)]->giveTo($object, $this->files[self::key($type, $id)]->field);
        }
    }

    private static function key(Type $type, FileId $id): string
    {
        return $type->definition->name->value . '/' . $id->value;
    }
}
