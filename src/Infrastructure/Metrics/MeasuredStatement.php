<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class MeasuredStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly RequestMeasures $measures, private readonly bool $asksForLock, private readonly bool $findsRowsLate)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        $since = hrtime(true);

        try {
            $result = parent::execute();

            return $this->findsRowsLate ? new MeasuredResult($result, $this->measures) : $result;
        } finally {
            $this->measures->query(hrtime(true) - $since, $this->asksForLock);
        }
    }
}
