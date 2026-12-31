<?php

declare(strict_types=1);

namespace App\Application\Files\Exception;

use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

final class FileNotFound extends \RuntimeException
{
    public static function of(TypeName $type, FileId $id): self
    {
        return new self(\sprintf('No object of the type "%s" has a file "%s".', $type->value, $id->value));
    }
}
