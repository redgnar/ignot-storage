<?php

declare(strict_types=1);

namespace App\Application\Metrics;

use App\Application\Files\PurgeFiles;
use App\Application\Files\TypesWithFiles;
use App\Application\Metrics\Port\Metrics;
use App\Application\Metrics\Port\UpkeepReader;
use Psr\Clock\ClockInterface;

/** What no request tells: every type gets its number each time, also 0, so that none of them stays after it is over. */
final readonly class MeasureUpkeep
{
    public function __construct(private UpkeepReader $upkeep, private TypesWithFiles $typesWithFiles, private Metrics $metrics, private ClockInterface $clock) {}

    public function __invoke(): void
    {
        $now = $this->clock->now();

        foreach ($this->upkeep->migrations() as $migration) {
            $this->metrics->migration($migration);
        }

        foreach ($this->typesWithFiles as $type) {
            $this->metrics->filesToRemove($type->definition->name, $this->upkeep->filesToRemove($type, $now->modify('-' . PurgeFiles::TIME_TO_NAME)));
        }

        $this->metrics->upkeepMeasured($now);
    }
}
