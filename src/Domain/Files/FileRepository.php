<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Type;

interface FileRepository
{
    /** Nobody else can change it until the end of the transaction. */
    public function find(Type $type, FileId $id): ?StoredFile;

    public function add(Type $type, StoredFile $file): void;

    /** Writes its state, the only thing about it that changes. */
    public function save(Type $type, StoredFile $file): void;
}
