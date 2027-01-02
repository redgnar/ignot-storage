<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\MigrationMeasures;
use App\Application\Metrics\Port\UpkeepReader;
use App\Domain\Files\FileState;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\FileRow;
use App\Infrastructure\Persistence\TypeTableNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

final readonly class DbalUpkeepReader implements UpkeepReader
{
    public function __construct(private Connection $connection) {}

    public function migrations(): MigrationMeasures
    {
        try {
            /** @var list<array{name: string, state: string, total: int|numeric-string|null, copied: int|numeric-string, failed: int|numeric-string}> $rows */
            $rows = $this->connection->fetchAllAssociative('SELECT t.name, m.state, m.total, m.copied, m.failed FROM migration_jobs m JOIN types t ON t.id = m.type_id ORDER BY m.id');
        } catch (DriverException $exception) {
            // Whoever looks again gets a new connection.
            $this->connection->close();

            throw $exception;
        }

        $last = [];

        foreach ($rows as $row) {
            $last[$row['name']] = new MigrationMeasure(
                new TypeName($row['name']),
                MigrationState::from($row['state']),
                $row['total'] === null ? null : (int) $row['total'],
                (int) $row['copied'],
                (int) $row['failed'],
            );
        }

        return new MigrationMeasures(...array_values($last));
    }

    public function filesToRemove(Type $type, \DateTimeImmutable $uploadedBefore): int
    {
        $table = TypeTableNames::files($type->definition->name);
        /** @var int|numeric-string $removing */
        $removing = $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE state = ?', $table), [FileState::Removing->value]);
        /** @var int|numeric-string $unnamed */
        $unnamed = $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE object_id IS NULL AND state <> ? AND created_at < ?', $table), [FileState::Removing->value, FileRow::moment($uploadedBefore)]);

        return (int) $removing + (int) $unnamed;
    }
}
