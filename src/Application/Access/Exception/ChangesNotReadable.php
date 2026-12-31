<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Domain\Types\TypeName;

final class ChangesNotReadable extends \RuntimeException
{
    public static function of(TypeName $type): self
    {
        return new self(\sprintf('The changes of the type "%s" are for a profile that reaches every object of it.', $type->value));
    }
}
