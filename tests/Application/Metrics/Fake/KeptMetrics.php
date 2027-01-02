<?php

declare(strict_types=1);

namespace App\Tests\Application\Metrics\Fake;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\Port\Metrics;
use App\Domain\Types\TypeName;

final class KeptMetrics implements Metrics
{
    /** @var list<MeasuredRequest> */
    public array $requests = [];

    /** @var list<string> in the order they came */
    public array $upkeep = [];

    public function request(MeasuredRequest $request): void
    {
        $this->requests[] = $request;
    }

    public function migration(MigrationMeasure $migration): void
    {
        $this->upkeep[] = \sprintf('%s is %s: %d left, %d copied, %d failed', $migration->type->value, $migration->state->value, $migration->left(), $migration->copied(), $migration->failed());
    }

    public function filesToRemove(TypeName $type, int $files): void
    {
        $this->upkeep[] = \sprintf('%s: %d files', $type->value, $files);
    }

    public function upkeepMeasured(\DateTimeImmutable $at): void
    {
        $this->upkeep[] = $at->format('H:i:s');
    }
}
