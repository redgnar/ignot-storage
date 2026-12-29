<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use App\Domain\Types\TypeName;

final class TypeAlreadyDefined extends \DomainException
{
    public static function named(TypeName $name): self
    {
        return new self(\sprintf('The type "%s" already exists with a different definition.', $name->value));
    }
}
