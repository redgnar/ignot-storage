<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\ObjectReferrers;
use App\Domain\Objects\ObjectId;

final class ObjectReferenced extends \RuntimeException
{
    private function __construct(string $message, public readonly ObjectReferrers $referrers)
    {
        parent::__construct($message);
    }

    public static function by(ObjectReferrers $referrers, ObjectId $id): self
    {
        return new self(\sprintf('The object "%s" cannot be deleted: others point at it, or at what would be deleted with it.', $id->value), $referrers);
    }
}
