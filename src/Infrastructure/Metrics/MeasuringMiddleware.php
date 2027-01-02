<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

final readonly class MeasuringMiddleware implements Middleware
{
    public function __construct(private RequestMeasures $measures) {}

    public function wrap(Driver $driver): Driver
    {
        return new MeasuredDriver($driver, $this->measures);
    }
}
