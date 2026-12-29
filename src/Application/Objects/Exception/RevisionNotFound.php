<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;

final class RevisionNotFound extends \RuntimeException
{
    public static function of(ObjectId $id, RevisionNumber $number): self
    {
        return new self(\sprintf('There is no kept revision %d of the object "%s".', $number->value, $id->value));
    }
}
