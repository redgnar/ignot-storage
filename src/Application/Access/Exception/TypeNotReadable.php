<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Domain\Types\TypeName;

/** Another token would not help: the profile has to be changed. */
final class TypeNotReadable extends \RuntimeException
{
    public static function named(TypeName $type): self
    {
        return new self(\sprintf('The type "%s" cannot be read with this profile: it does not show every field, or its filter does not fit the type.', $type->value));
    }
}
