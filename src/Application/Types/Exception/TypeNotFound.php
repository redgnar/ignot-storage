<?php

declare(strict_types=1);

namespace App\Application\Types\Exception;

final class TypeNotFound extends \RuntimeException
{
    public static function named(string $name): self
    {
        return new self(\sprintf('There is no type "%s".', $name));
    }
}
