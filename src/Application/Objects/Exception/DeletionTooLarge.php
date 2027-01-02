<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class DeletionTooLarge extends \RuntimeException
{
    /** @param ObjectId|null $id null when several are deleted */
    public static function of(?ObjectId $id, int $objects, int $values): self
    {
        if ($id === null) {
            return new self(\sprintf('The request would change more than %d objects, with those its deletions take along or clear, or replace, delete or clear contents of more than %d values together. Send fewer writes at once.', $objects, $values));
        }

        return new self(\sprintf('Deleting the object "%s" would change more than %d objects, or others with more than %d values together. Delete those that point at it or depend on it first, and to erase it, erase those that were deleted before.', $id->value, $objects, $values));
    }
}
