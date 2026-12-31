<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Port\TypeStatistics;
use Psr\Clock\ClockInterface;

final readonly class RefreshStatistics
{
    public function __construct(private ActiveTypes $types, private TypeStatistics $statistics, private ClockInterface $clock) {}

    /** @return \Generator<int, RefreshedType> each as soon as it is done */
    public function __invoke(): \Generator
    {
        foreach ($this->types as $type) {
            $began = $this->seconds();
            $this->statistics->renew($type);

            yield new RefreshedType($type->definition->name, $this->seconds() - $began);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
