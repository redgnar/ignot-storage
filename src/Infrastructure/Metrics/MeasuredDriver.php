<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class MeasuredDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly RequestMeasures $measures)
    {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): Connection
    {
        // The others have sent every row by the time a query is answered.
        return new MeasuredConnection(parent::connect($params), $this->measures, ($params['driver'] ?? '') === 'pdo_sqlite');
    }
}
