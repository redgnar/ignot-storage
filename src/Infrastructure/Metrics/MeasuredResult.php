<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Result;

/** SQLite does most of its work while the rows are fetched. */
final class MeasuredResult extends AbstractResultMiddleware
{
    public function __construct(Result $result, private readonly RequestMeasures $measures)
    {
        parent::__construct($result);
    }

    public function fetchNumeric(): array|false
    {
        $since = hrtime(true);
        $row = parent::fetchNumeric();
        $this->measures->fetch(hrtime(true) - $since);

        return $row;
    }

    public function fetchAssociative(): array|false
    {
        $since = hrtime(true);
        $row = parent::fetchAssociative();
        $this->measures->fetch(hrtime(true) - $since);

        return $row;
    }

    public function fetchOne(): mixed
    {
        $since = hrtime(true);
        $value = parent::fetchOne();
        $this->measures->fetch(hrtime(true) - $since);

        return $value;
    }

    public function fetchAllNumeric(): array
    {
        $since = hrtime(true);
        $rows = parent::fetchAllNumeric();
        $this->measures->fetch(hrtime(true) - $since);

        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        $since = hrtime(true);
        $rows = parent::fetchAllAssociative();
        $this->measures->fetch(hrtime(true) - $since);

        return $rows;
    }

    public function fetchFirstColumn(): array
    {
        $since = hrtime(true);
        $values = parent::fetchFirstColumn();
        $this->measures->fetch(hrtime(true) - $since);

        return $values;
    }
}
