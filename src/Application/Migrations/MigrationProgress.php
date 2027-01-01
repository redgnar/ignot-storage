<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Migrations\Migration;

final readonly class MigrationProgress
{
    /**
     * @param int $objects how many were looked at since the progress before
     * @param \Exception|null $failure why nothing more is done about it in this run
     */
    public function __construct(public Migration $migration, public int $objects, public ?\Exception $failure = null) {}
}
