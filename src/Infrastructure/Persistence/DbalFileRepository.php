<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Files\FieldMoves;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** @phpstan-import-type Row from FileRow */
final readonly class DbalFileRepository implements FileRepository
{
    private const int AT_ONCE = 10_000;

    public function __construct(private Connection $connection) {}

    public function find(Type $type, FileId $id): ?StoredFile
    {
        return $this->findAll($type, new FileIds($id))->of($id);
    }

    public function findAll(Type $type, FileIds $ids): StoredFiles
    {
        $lock = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $files = [];

        foreach (self::chunks($ids) as $some) {
            /** @var list<Row> $rows */
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT * FROM %s WHERE id IN (?) ORDER BY id', TypeTableNames::files($type->definition->name)) . $lock,
                [$some],
                [ArrayParameterType::STRING],
            );
            array_push($files, ...array_map(FileRow::read(...), $rows));
        }

        return new StoredFiles(...$files);
    }

    public function add(Type $type, StoredFile $file): void
    {
        $this->connection->insert(TypeTableNames::files($type->definition->name), FileRow::write($file));
    }

    public function save(Type $type, StoredFile $file): void
    {
        $this->connection->update(TypeTableNames::files($type->definition->name), array_diff_key(FileRow::write($file), ['id' => true]), ['id' => $file->id->value]);
    }

    public function give(Type $type, FileIds $ids, ObjectId $object): void
    {
        foreach (self::chunks($ids) as $some) {
            $this->connection->executeStatement(
                \sprintf('UPDATE %s SET object_id = ? WHERE id IN (?)', TypeTableNames::files($type->definition->name)),
                [$object->value, $some],
                [1 => ArrayParameterType::STRING],
            );
        }
    }

    public function named(Type $type, ObjectId $object): FileIds
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(\sprintf('SELECT id FROM %s WHERE object_id = ? AND state = ?', TypeTableNames::files($type->definition->name)), [$object->value, FileState::Stored->value]);

        return self::ids($ids);
    }

    public function ofObjects(Type $type, ObjectIds $objects): FileIds
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE object_id IN (?) AND state <> ?', TypeTableNames::files($type->definition->name)),
            [array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($objects, false)), FileState::Removing->value],
            [ArrayParameterType::STRING],
        );

        return self::ids($ids);
    }

    public function remove(Type $type, FileIds $ids, \DateTimeImmutable $now): void
    {
        foreach (self::chunks($ids) as $some) {
            $this->connection->executeStatement(
                \sprintf('UPDATE %s SET state = ?, removed_at = ? WHERE id IN (?)', TypeTableNames::files($type->definition->name)),
                [FileState::Removing->value, FileRow::moment($now), $some],
                [2 => ArrayParameterType::STRING],
            );
        }
    }

    public function toRemove(Type $type, \DateTimeImmutable $uploadedBefore, ?FileId $after, int $limit): FileIds
    {
        $found = [];

        // Two queries, because each has an index of its own.
        foreach ([['state = ?', [FileState::Removing->value]], ['object_id IS NULL AND state <> ? AND created_at < ?', [FileState::Removing->value, FileRow::moment($uploadedBefore)]]] as [$condition, $values]) {
            /** @var list<string> $ids */
            $ids = $this->connection->fetchFirstColumn(
                \sprintf('SELECT id FROM %s WHERE %s%s ORDER BY id LIMIT %d', TypeTableNames::files($type->definition->name), $condition, $after === null ? '' : ' AND id > ?', $limit),
                [...$values, ...$after === null ? [] : [$after->value]],
            );
            array_push($found, ...$ids);
        }

        sort($found, \SORT_STRING);

        return self::ids(\array_slice($found, 0, $limit));
    }

    public function move(Type $type, FieldMoves $moves, \DateTimeImmutable $now): void
    {
        $places = $parameters = $left = [];

        foreach ($moves as $from => $to) {
            if ($to !== null) {
                $places[] = 'WHEN ? THEN ?';
                array_push($parameters, $from, $to->value);
            } elseif (!$type->definition->versioned) {
                $left[] = $from;
            }
        }

        $table = TypeTableNames::files($type->definition->name);

        if ($left !== []) {
            $this->connection->executeStatement(
                \sprintf('UPDATE %s SET state = ?, removed_at = ? WHERE field IN (?) AND state <> ?', $table),
                [FileState::Left->value, FileRow::moment($now), $left, FileState::Removing->value],
                [2 => ArrayParameterType::STRING],
            );
        }

        if ($places !== []) {
            // In one statement, because two fields can change places. What was left behind keeps the name it had.
            $this->connection->executeStatement(\sprintf('UPDATE %s SET field = CASE field %s ELSE field END WHERE state <> ?', $table, implode(' ', $places)), [...$parameters, FileState::Left->value]);
        }
    }

    public function left(Type $type, \DateTimeImmutable $until, int $limit): FileIds
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE state = ? AND removed_at <= ? ORDER BY id LIMIT %d', TypeTableNames::files($type->definition->name), $limit),
            [FileState::Left->value, FileRow::moment($until)],
        );

        return self::ids($ids);
    }

    public function delete(Type $type, FileId $id): void
    {
        $this->connection->delete(TypeTableNames::files($type->definition->name), ['id' => $id->value]);
    }

    /** @param list<string> $ids */
    private static function ids(array $ids): FileIds
    {
        return new FileIds(...array_map(static fn(string $id): FileId => new FileId($id), $ids));
    }

    /** @return list<list<string>> */
    private static function chunks(FileIds $ids): array
    {
        return array_chunk(array_map(static fn(FileId $id): string => $id->value, iterator_to_array($ids, false)), self::AT_ONCE);
    }
}
