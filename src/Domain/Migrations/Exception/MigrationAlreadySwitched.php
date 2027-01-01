<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Exception;

use App\Domain\Migrations\MigrationId;

final class MigrationAlreadySwitched extends \DomainException
{
    public static function of(MigrationId $id): self
    {
        return new self(\sprintf('The migration %s has switched already, and the type has its new definition. Only another migration can change it back.', $id->value));
    }
}
