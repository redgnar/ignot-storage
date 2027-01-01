<?php

declare(strict_types=1);

namespace App\Application\Types\Exception;

use App\Application\Types\SharedValues;
use App\Domain\Types\TypeName;

final class ValuesShared extends \RuntimeException
{
    private function __construct(string $message, public readonly SharedValues $values)
    {
        parent::__construct($message);
    }

    public static function in(TypeName $type, SharedValues $values): self
    {
        return new self(\sprintf('The type "%s" is not changed: objects share values that would be unique.', $type->value), $values);
    }
}
