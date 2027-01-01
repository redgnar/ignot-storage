<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeName;

final class TypeIsMigrating extends \DomainException
{
    public static function by(MigrationId $migration, TypeName $type): self
    {
        return new self(\sprintf('The type "%s" is being migrated. Its objects can be read, and be written again after the migration %s.', $type->value, $migration->value));
    }
}
