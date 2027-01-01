<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class MeasuredConnection extends AbstractConnectionMiddleware
{
    /** The row of a type is what its writes wait for, on SQLite too, which takes its only lock there. */
    private const string LOCKING = '/ FOR (NO KEY UPDATE|UPDATE|KEY SHARE|SHARE)| LOCK IN SHARE MODE|pg_advisory_xact_lock|^UPDATE types /';

    public function __construct(Connection $connection, private readonly RequestMeasures $measures, private readonly bool $findsRowsLate)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        $since = hrtime(true);
        $statement = parent::prepare($sql);
        $this->measures->fetch(hrtime(true) - $since);

        return new MeasuredStatement($statement, $this->measures, self::asksForLock($sql), $this->findsRowsLate);
    }

    public function query(string $sql): Result
    {
        $since = hrtime(true);

        try {
            $result = parent::query($sql);

            return $this->findsRowsLate ? new MeasuredResult($result, $this->measures) : $result;
        } finally {
            $this->measures->query(hrtime(true) - $since, self::asksForLock($sql));
        }
    }

    public function exec(string $sql): int|string
    {
        $since = hrtime(true);

        try {
            return parent::exec($sql);
        } finally {
            $this->measures->query(hrtime(true) - $since, self::asksForLock($sql));
        }
    }

    public function beginTransaction(): void
    {
        $since = hrtime(true);

        try {
            parent::beginTransaction();
        } finally {
            $this->measures->fetch(hrtime(true) - $since);
        }
    }

    public function commit(): void
    {
        $since = hrtime(true);

        try {
            parent::commit();
        } finally {
            $this->measures->fetch(hrtime(true) - $since);
        }
    }

    public function rollBack(): void
    {
        $since = hrtime(true);

        try {
            parent::rollBack();
        } finally {
            $this->measures->fetch(hrtime(true) - $since);
        }
    }

    public static function asksForLock(string $sql): bool
    {
        return preg_match(self::LOCKING, $sql) === 1;
    }
}
