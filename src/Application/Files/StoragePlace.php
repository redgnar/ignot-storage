<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

/** Where some bytes are in the storage. */
final readonly class StoragePlace
{
    /** @param FileId|null $id null when no file of a type can be there */
    public function __construct(public string $path, public \DateTimeImmutable $written, public ?TypeName $type, public ?FileId $id) {}
}
