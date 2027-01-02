<?php

declare(strict_types=1);

namespace App\Application\Metrics\Port;

use App\Application\Metrics\MigrationMeasures;
use App\Domain\Types\Type;

interface UpkeepReader
{
    /** The last migration of every type that had one. */
    public function migrations(): MigrationMeasures;

    /** How many files the next purge would remove. */
    public function filesToRemove(Type $type, \DateTimeImmutable $uploadedBefore): int;
}
