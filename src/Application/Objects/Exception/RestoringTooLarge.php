<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ObjectId;

final class RestoringTooLarge extends \RuntimeException
{
    public static function of(ObjectId $id, int $objects, int $values, int $bytes): self
    {
        return new self(\sprintf('Restoring the object "%s" with what was deleted would change more than %d objects, or others with more than %d values or %d MiB together. Restore it without "with", and the others one by one.', $id->value, $objects, $values, intdiv($bytes, 1024 ** 2)));
    }
}
