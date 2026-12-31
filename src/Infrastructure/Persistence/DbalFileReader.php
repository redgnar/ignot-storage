<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Files\Port\FileReader;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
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
}
