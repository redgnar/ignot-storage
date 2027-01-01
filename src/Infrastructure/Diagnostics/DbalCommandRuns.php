<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Diagnostics\CommandRun;
use App\Application\Diagnostics\Port\CommandRuns;
use App\Application\Diagnostics\StoreCommand;
use App\Infrastructure\Persistence\FileRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;

final readonly class DbalCommandRuns implements CommandRuns
{
    private const array TYPES = ['has_failed' => Types::BOOLEAN];

    public function __construct(private Connection $connection) {}

    public function last(StoreCommand $command): ?CommandRun
    {
        /** @var array{ran_at: string, has_failed: bool|int|string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT ran_at, has_failed FROM command_runs WHERE command = ?', [$command->value]);

        return $row === false ? null : new CommandRun(new \DateTimeImmutable($row['ran_at'], new \DateTimeZone('UTC')), (bool) $row['has_failed']);
    }

    public function keep(StoreCommand $command, CommandRun $run): void
    {
        $row = ['ran_at' => FileRow::moment($run->at), 'has_failed' => $run->hasFailed];

        // MariaDB counts only rows that change, and the same second twice changes none.
        if ($this->connection->update('command_runs', $row, ['command' => $command->value], self::TYPES) > 0 || $this->last($command) !== null) {
            return;
        }

        try {
            $this->connection->insert('command_runs', ['command' => $command->value] + $row, self::TYPES);
        } catch (UniqueConstraintViolationException) {
            // Another one has just ended too.
        }
    }
}
