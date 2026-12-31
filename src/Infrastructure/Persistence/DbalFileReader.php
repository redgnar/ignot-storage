<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Files\Port\FileReader;
use App\Application\Objects\LocatedField;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;

/** @phpstan-import-type Row from FileRow */
final readonly class DbalFileReader implements FileReader
{
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler) {}

    public function find(VisibleType $type, FileId $id): ?StoredFile
    {
        $select = $this->connection->createQueryBuilder()->select('f.*')->from(TypeTableNames::files($type->type->definition->name), 'f');
        $select->where('f.id = ' . $select->createNamedParameter($id->value));
        /** @var Row|false $row */
        $row = $this->compiler->within($select, $type, 'f.object_id')->fetchAssociative();

        $file = $row === false ? null : FileRow::read($row);
        $field = $file === null ? null : LocatedField::find($type->type->definition->fields, $file->field->value);

        return $field instanceof LocatedField ? $file : null;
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
