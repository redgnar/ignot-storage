<?php

declare(strict_types=1);

namespace App\Application\Metrics\Port;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MigrationMeasure;
use App\Domain\Types\TypeName;

/** Takes measurements. None of it ever fails or waits: what cannot be delivered is lost. */
interface Metrics
{
    public function request(MeasuredRequest $request): void;

    public function migration(MigrationMeasure $migration): void;

    public function filesToRemove(TypeName $type, int $files): void;

    /** Says that everything that is no request was measured at that moment. */
    public function upkeepMeasured(\DateTimeImmutable $at): void;
}
