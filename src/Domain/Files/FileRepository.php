<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

interface FileRepository
{
    /** Nobody else can change it until the end of the transaction. */
    public function find(Type $type, FileId $id): ?StoredFile;

    /** As find(), for those that are there. */
    public function findAll(Type $type, FileIds $ids): StoredFiles;

    public function add(Type $type, StoredFile $file): void;

    /** Writes its state. */
    public function save(Type $type, StoredFile $file): void;

    /** Writes that they belong to the object, which has to be there. */
    public function give(Type $type, FileIds $ids, ObjectId $object): void;
}
