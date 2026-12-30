<?php

declare(strict_types=1);

namespace App\Domain\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class ObjectIsDeleted extends \DomainException
{
    public static function of(ObjectId $id): self
    {
        return new self(\sprintf('The object "%s" was deleted.', $id->value));
    }
}
