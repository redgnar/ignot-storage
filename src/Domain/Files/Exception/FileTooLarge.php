<?php

declare(strict_types=1);

namespace App\Domain\Files\Exception;

use App\Domain\Types\Field\FileMaxSize;

final class FileTooLarge extends \DomainException
{
    public static function over(FileMaxSize $limit): self
    {
        return new self(\sprintf('A file of this field has at most %d bytes.', $limit->value));
    }
}
