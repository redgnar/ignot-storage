<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Connection;

/** Breaks off before one of its statements, or lets something happen before each of them. */
final class BreakingConnection extends Connection
{
    public ?int $statementsLeft = null;

    /** What it breaks off with. An error is for a process that dies. */
    public \Throwable $failure;

    /** @var (\Closure(): void)|null */
    public ?\Closure $beforeEach = null;

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        // Those of savepoints are DBAL's own, and it cannot go on without them.
        if ($this->statementsLeft !== null && !str_contains($sql, 'SAVEPOINT') && --$this->statementsLeft < 0) {
            $this->statementsLeft = null;

            throw $this->failure ?? new \RuntimeException('Interrupted.');
        }

        if ($this->beforeEach !== null && !$this->isTransactionActive()) {
            ($this->beforeEach)();
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
