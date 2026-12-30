<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class DeletionTooLarge extends \RuntimeException
{
    public static function of(ObjectId $id, int $limit): self
    {
        return new self(\sprintf('Deleting the object "%s" would change more than %d objects. Delete those that point at it or depend on it first, and to erase it, erase those that were deleted before.', $id->value, $limit));
    }
}
