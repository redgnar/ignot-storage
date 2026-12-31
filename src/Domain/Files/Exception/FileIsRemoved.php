<?php

declare(strict_types=1);

namespace App\Domain\Files\Exception;

use App\Domain\Files\FileId;

final class FileIsRemoved extends \DomainException
{
    public static function of(FileId $id): self
    {
        return new self(\sprintf('The file "%s" was removed.', $id->value));
    }
}
