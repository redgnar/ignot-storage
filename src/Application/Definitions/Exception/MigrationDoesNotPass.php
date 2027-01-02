<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

use App\Domain\Types\TypeName;

final class MigrationDoesNotPass extends \RuntimeException
{
    public static function of(TypeName $type): self
    {
        return new self(\sprintf('The migration of the type %s was not started.', $type->value));
    }
}
