<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Diagnostics\Port\StoredAmounts;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\FileRow;
use App\Infrastructure\Persistence\TypeTableNames;
use Doctrine\DBAL\Connection;

final readonly class DbalStoredAmounts implements StoredAmounts
{
    public function __construct(private Connection $connection) {}

    public function objects(Type $type, int $most): int
    {
        return $this->count('SELECT id FROM ' . TypeTableNames::data($type->definition->name, $type->version->major), [], $most);
    }

    public function tokensEndedBefore(\DateTimeImmutable $moment, int $most): int
    {
        return $this->count('SELECT hash FROM access_tokens WHERE ends_at < ?', [FileRow::moment($moment)], $most);
    }

    /** @param list<string> $parameters */
    private function count(string $select, array $parameters, int $most): int
    {
        /** @var int|numeric-string $count */
        $count = $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM (%s LIMIT %d) few', $select, $most), $parameters);

        return (int) $count;
    }
}
