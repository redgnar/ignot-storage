<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Migrations\Migration;

/** Somebody has started it already. */
final readonly class WaitForMigrationStep implements PlanStep
{
    public function __construct(public Migration $migration) {}
}
