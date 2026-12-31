<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;

interface FileRepository
{
    /** Nobody else can change it until the end of the transaction. */
    public function find(Type $type, FileId $id): ?StoredFile;

    /** As find(), for those that are there. */
    public function findAll(Type $type, FileIds $ids): StoredFiles;

    public function add(Type $type, StoredFile $file): void;

    public function save(Type $type, StoredFile $file): void;

    /** Writes that they belong to the object, which has to be there. */
    public function give(Type $type, FileIds $ids, ObjectId $object): void;

    /** Those an object can name again. */
    public function named(Type $type, ObjectId $object): FileIds;

    /** All that belong to the objects. */
    public function ofObjects(Type $type, ObjectIds $objects): FileIds;

    /** From the end of the transaction on nobody can have them. Their bytes and what is known about them go later. */
    public function remove(Type $type, FileIds $ids, \DateTimeImmutable $now): void;

    /** The first ones that are removed, or uploaded before that time and not named by an object since. */
    public function toRemove(Type $type, \DateTimeImmutable $uploadedBefore, ?FileId $after, int $limit): FileIds;

    /** They follow their fields. For a type that keeps no revisions, those of a field that goes are left behind. */
    public function move(Type $type, FieldMoves $moves, \DateTimeImmutable $now): void;

    /** Those that were left behind until that time. */
    public function left(Type $type, \DateTimeImmutable $until, int $limit): FileIds;

    /** Forgets the file. */
    public function delete(Type $type, FileId $id): void;
}
