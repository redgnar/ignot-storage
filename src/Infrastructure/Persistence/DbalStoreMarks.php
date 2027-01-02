<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\StoreMarks;
use App\Domain\Objects\StoreMark;
use Doctrine\DBAL\Connection;

final readonly class DbalStoreMarks implements StoreMarks
{
    private const array ONLY = ['id' => 1];

    public function __construct(private Connection $connection) {}

    /** @phpstan-impure */
    public function current(): ?StoreMark
    {
        $mark = $this->connection->fetchOne('SELECT mark FROM store_mark');

        return \is_string($mark) ? new StoreMark($mark) : null;
    }

    public function put(StoreMark $mark): void
    {
        $this->connection->transactional(function () use ($mark): void {
            $this->connection->delete('store_mark', self::ONLY);
            $this->connection->insert('store_mark', ['mark' => $mark->value] + self::ONLY);
        });
    }
}
