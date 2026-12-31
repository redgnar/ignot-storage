<?php

declare(strict_types=1);

namespace App\Application\Migrations\Exception;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeName;

final class MigrationNotFound extends \RuntimeException
{
    public static function of(TypeName $type, MigrationId $id): self
    {
        return new self(\sprintf('The type "%s" has no migration %s.', $type->value, $id->value));
    }
}
