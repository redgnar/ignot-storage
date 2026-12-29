<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final class ObjectNotFound extends \RuntimeException
{
    public static function of(TypeName $type, ObjectId $id): self
    {
        return new self(\sprintf('There is no object "%s" of the type "%s".', $id->value, $type->value));
    }
}
