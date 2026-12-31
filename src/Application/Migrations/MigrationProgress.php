<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Migrations\Migration;

final readonly class MigrationProgress
{
    /** @param \Exception|null $failure why nothing more is done about it in this run */
    public function __construct(public Migration $migration, public ?\Exception $failure) {}
}
