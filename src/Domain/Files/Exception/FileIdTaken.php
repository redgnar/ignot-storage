<?php

declare(strict_types=1);

namespace App\Domain\Files\Exception;

use App\Domain\Files\FileId;

final class FileIdTaken extends \DomainException
{
    public static function of(FileId $id): self
    {
        return new self(\sprintf('The id "%s" belongs to another file: with other bytes, another name or media type, or for another field.', $id->value));
    }
}
