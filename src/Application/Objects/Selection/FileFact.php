<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Domain\Files\FileFacts;

/** What can be shown of a file, beside its id. */
enum FileFact: string
{
    case Name = 'name';
    case MediaType = 'media_type';
    case Size = 'size';
    case Hash = 'sha256';

    public function of(FileFacts $facts): string|int
    {
        return match ($this) {
            self::Name => $facts->name->value,
            self::MediaType => $facts->mediaType->value,
            self::Size => $facts->size->value,
            self::Hash => $facts->hash->value,
        };
    }
}
