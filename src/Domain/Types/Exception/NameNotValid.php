<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use App\Domain\Types\Name;

final class NameNotValid extends \DomainException
{
    public static function of(string $value): self
    {
        return new self(\sprintf(
            '"%s" is not a valid name: a lowercase letter, then lowercase letters, digits or underscores, at most %d characters.',
            $value,
            Name::MAX_LENGTH,
        ));
    }

    public static function reserved(string $value): self
    {
        return new self(\sprintf('"%s" is a name reserved by the store.', $value));
    }
}
