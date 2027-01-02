<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

/** It does not say by what: the object can be deleted, or out of reach for who writes. */
final class ObjectIdTaken extends \RuntimeException
{
    public static function of(ObjectId $id): self
    {
        return new self(\sprintf('No object can be created with the id "%s": it is taken.', $id->value));
    }
}
