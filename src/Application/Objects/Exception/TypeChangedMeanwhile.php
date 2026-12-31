<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Types\TypeName;

final class TypeChangedMeanwhile extends \RuntimeException
{
    public static function of(TypeName $type, \Throwable $previous): self
    {
        return new self(\sprintf('The type "%s" was changed while its objects were read. Try again.', $type->value), previous: $previous);
    }
}
