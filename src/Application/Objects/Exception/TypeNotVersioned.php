<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Types\TypeName;

final class TypeNotVersioned extends \RuntimeException
{
    public static function named(TypeName $type): self
    {
        return new self(\sprintf('The type "%s" is not versioned, so no revisions of its objects are kept.', $type->value));
    }
}
