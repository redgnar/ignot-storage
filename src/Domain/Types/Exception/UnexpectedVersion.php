<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use App\Domain\Types\TypeVersion;

final class UnexpectedVersion extends \RuntimeException
{
    public static function of(TypeVersion $expected, TypeVersion $actual): self
    {
        return new self(\sprintf('Version %s was expected, and the type is at version %s.', $expected->toString(), $actual->toString()));
    }
}
