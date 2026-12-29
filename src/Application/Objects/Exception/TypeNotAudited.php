<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Types\TypeName;

final class TypeNotAudited extends \RuntimeException
{
    public static function named(TypeName $type): self
    {
        return new self(\sprintf('The type "%s" is not audited.', $type->value));
    }
}
