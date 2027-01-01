<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\TakenValues;
use App\Domain\Objects\ObjectId;

final class ValueTaken extends \RuntimeException
{
    private function __construct(string $message, public readonly TakenValues $values)
    {
        parent::__construct($message);
    }

    public static function by(TakenValues $values, ObjectId $id): self
    {
        return new self(\sprintf('The object "%s" cannot have this content: other objects have values of it that are unique.', $id->value), $values);
    }
}
