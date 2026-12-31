<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Domain\Access\ProfileName;

final class ProfileNotFound extends \RuntimeException
{
    public static function named(ProfileName $name): self
    {
        return new self(\sprintf('There is no profile "%s".', $name->value));
    }
}
