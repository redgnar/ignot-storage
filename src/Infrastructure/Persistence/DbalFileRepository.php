<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectId;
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
        $this->connection->update(TypeTableNames::files($type->definition->name), ['state' => $file->state->value], ['id' => $file->id->value]);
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

    /** @return list<list<string>> */
    private static function chunks(FileIds $ids): array
    {
        return array_chunk(array_map(static fn(FileId $id): string => $id->value, iterator_to_array($ids, false)), self::AT_ONCE);
    }
}
