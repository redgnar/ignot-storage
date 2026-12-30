<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Field\MediaType;

/** What is known about a file without its bytes. */
final readonly class FileFacts
{
    public function __construct(
        public FileName $name,
        public MediaType $mediaType,
        public FileSize $size,
        public FileHash $hash,
    ) {}

    public function equal(self $other): bool
    {
        return $this->name->value === $other->name->value
            && $this->mediaType->value === $other->mediaType->value
            && $this->size->value === $other->size->value
            && $this->hash->value === $other->hash->value;
    }
}
