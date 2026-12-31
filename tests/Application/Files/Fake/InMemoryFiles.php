<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Access\VisibleType;
use App\Application\Files\Port\FileReader;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectPresence;
use App\Domain\Files\FieldMoves;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use App\Tests\Application\Objects\Fake\InMemoryObjects;

final class InMemoryFiles implements FileReader, FileRepository
{
    /** Without them no file of only some objects can be looked for. */
    public ?InMemoryObjects $objects = null;

    /** @var array<string, StoredFile> */
    private array $files = [];

    public function find(Type|VisibleType $type, FileId $id): ?StoredFile
    {
        $file = $this->files[self::key($type instanceof VisibleType ? $type->type : $type, $id)] ?? null;

        if ($type instanceof VisibleType && $type->rows !== null && ($file?->object === null || ($this->objects ?? throw new \LogicException('Nothing says which objects there are.'))->presence($type, $file->object) !== ObjectPresence::There)) {
            return null;
        }

        if ($file === null || ($type instanceof VisibleType && !LocatedField::find($type->type->definition->fields, $file->field->value) instanceof LocatedField)) {
            return null;
        }

        return clone $file;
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

    public function named(Type $type, ObjectId $object): FileIds
    {
        return self::ids(array_filter($this->all($type), static fn(StoredFile $file): bool => $file->object?->value === $object->value && $file->isStored()));
    }

    public function move(Type $type, FieldMoves $moves, \DateTimeImmutable $now): void
    {
        throw new \LogicException('No test of these files migrates a type.');
    }

    public function left(Type $type, \DateTimeImmutable $until, int $limit): FileIds
    {
        return new FileIds();
    }

    public function ofObjects(Type $type, ObjectIds $objects): FileIds
    {
        return self::ids(array_filter($this->all($type), static fn(StoredFile $file): bool => $file->object !== null && $objects->has($file->object) && !$file->isRemoved()));
    }

    public function remove(Type $type, FileIds $ids, \DateTimeImmutable $now): void
    {
        foreach ($ids as $id) {
            $file = $this->files[self::key($type, $id)];
            $this->files[self::key($type, $id)] = new StoredFile($file->id, $file->field, $file->facts, $file->uploaded, FileState::Removing, $file->object, $now);
        }
    }

    public function toRemove(Type $type, \DateTimeImmutable $uploadedBefore, ?FileId $after, int $limit): FileIds
    {
        return self::ids(\array_slice(array_filter(
            $this->all($type),
            static fn(StoredFile $file): bool => ($after === null || $file->id->value > $after->value) && ($file->isRemoved() || ($file->object === null && $file->uploaded->at < $uploadedBefore)),
        ), 0, $limit));
    }

    public function delete(Type $type, FileId $id): void
    {
        unset($this->files[self::key($type, $id)]);
    }

    public function page(Type $type, ?FileId $after, int $limit): StoredFiles
    {
        return new StoredFiles(...\array_slice(array_filter($this->all($type), static fn(StoredFile $file): bool => $after === null || $file->id->value > $after->value), 0, $limit));
    }

    /** @return array<string, StoredFile> */
    private function all(Type $type): array
    {
        ksort($this->files, \SORT_STRING);

        return array_filter($this->files, static fn(string $key): bool => str_starts_with($key, $type->definition->name->value . '/'), \ARRAY_FILTER_USE_KEY);
    }

    /** @param array<StoredFile> $files */
    private static function ids(array $files): FileIds
    {
        return new FileIds(...array_values(array_map(static fn(StoredFile $file): FileId => $file->id, $files)));
    }

    private static function key(Type $type, FileId $id): string
    {
        return $type->definition->name->value . '/' . $id->value;
    }
}
