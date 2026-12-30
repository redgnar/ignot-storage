<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class DeletionTooLarge extends \RuntimeException
{
    public static function of(ObjectId $id, int $limit): self
    {
        return new self(\sprintf('Deleting the object "%s" would change more than %d objects. Delete some of those that point at it first.', $id->value, $limit));
    }
}
