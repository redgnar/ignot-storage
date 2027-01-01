<?php

declare(strict_types=1);

namespace App\Infrastructure\Diagnostics;

use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\CountedShapes;
use App\Application\Diagnostics\Port\ListCounts;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\FileRow;
use Doctrine\DBAL\Connection;

final readonly class DbalListCounts implements ListCounts
{
    public function __construct(private Connection $connection) {}

    public function of(Type $type, \DateTimeImmutable $usedSince): CountedShapes
    {
        $of = [$type->id->value, $type->version->major->value];
        /** @var array{since: string, left_out_at: string|null, timed_since: string|null}|false $counted */
        $counted = $this->connection->fetchAssociative('SELECT since, left_out_at, timed_since FROM list_counts WHERE type_id = ? AND major = ?', $of);
        /** @var list<array{shape: string, calls: int|numeric-string, total: int|numeric-string, longest: int|numeric-string, logarithms: float|numeric-string, last_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT shape, calls, total, longest, logarithms, last_at FROM list_shapes WHERE type_id = ? AND major = ? AND last_at >= ?', [...$of, FileRow::moment($usedSince)]);

        return $counted === false ? new CountedShapes() : new CountedShapes(
            self::moment($counted['since']),
            self::moment($counted['left_out_at']),
            self::moment($counted['timed_since']),
            ...array_map(static fn(array $row): CountedShape => new CountedShape(
                ShapeDocument::read($row['shape']),
                (int) $row['calls'],
                (int) $row['total'] / 1_000_000,
                (int) $row['longest'] / 1_000_000,
                (int) $row['calls'] === 0 ? 0.0 : exp((float) $row['logarithms'] / (int) $row['calls']) / 1_000_000,
                self::moment($row['last_at']),
            ), $rows),
        );
    }

    /** @return ($moment is null ? null : \DateTimeImmutable) */
    private static function moment(?string $moment): ?\DateTimeImmutable
    {
        return $moment === null ? null : new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));
    }
}
