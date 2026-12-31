<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Connection;

/** Lets something happen between two queries of one transaction. */
final class InterruptedConnection extends Connection
{
    /** @var (\Closure(): void)|null */
    public ?\Closure $afterTheFirst = null;

    public int $reads = 0;

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        ++$this->reads;
        $rows = parent::fetchAllAssociative($query, $params, $types);
        $this->interrupt();

        return $rows;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        ++$this->reads;
        $row = parent::fetchAssociative($query, $params, $types);
        $this->interrupt();

        return $row;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        $value = parent::fetchOne($query, $params, $types);
        $this->interrupt();

        return $value;
    }

    private function interrupt(): void
    {
        $happens = $this->afterTheFirst;
        $this->afterTheFirst = null;

        if ($happens !== null) {
            $happens();
        }
    }
}
