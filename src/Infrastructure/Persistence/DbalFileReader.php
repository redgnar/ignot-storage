<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Files\Port\FileReader;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;

/** @phpstan-import-type Row from FileRow */
final readonly class DbalFileReader implements FileReader
{
    public function __construct(private Connection $connection) {}

    public function find(Type $type, FileId $id): ?StoredFile
    {
        /** @var Row|false $row */
        $row = $this->connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE id = ?', TypeTableNames::files($type->definition->name)), [$id->value]);

        return $row === false ? null : FileRow::read($row);
    }

    public function page(Type $type, ?FileId $after, int $limit): StoredFiles
    {
        $query = $this->connection->createQueryBuilder()->select('*')->from(TypeTableNames::files($type->definition->name))->orderBy('id')->setMaxResults($limit);

        if ($after !== null) {
            $query->where('id > ' . $query->createNamedParameter($after->value));
        }

        /** @var list<Row> $rows */
        $rows = $query->fetchAllAssociative();

        return new StoredFiles(...array_map(FileRow::read(...), $rows));
    }
}
