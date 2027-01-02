<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

use App\Application\Definitions\Apply\RunningMigration;

final class MigrationStopped extends \RuntimeException
{
    public static function of(RunningMigration $migration): self
    {
        return new self(\sprintf('The migration %s of the type %s is %s%s', $migration->id->value, $migration->type->value, $migration->state->value, $migration->obstacle === null ? '.' : ': ' . $migration->obstacle));
    }
}
