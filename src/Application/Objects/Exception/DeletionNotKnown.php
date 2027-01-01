<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class DeletionNotKnown extends \RuntimeException
{
    public static function of(ObjectId $id): self
    {
        return new self(\sprintf('The object "%s" was deleted before the store kept what goes with a deletion, so what was deleted with it is not known. Restore it without "with", and the others one by one.', $id->value));
    }
}
