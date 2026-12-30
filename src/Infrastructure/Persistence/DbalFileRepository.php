<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileRepository;
use App\Domain\Files\FileSize;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Type;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DbalFileRepository implements FileRepository
{
    public function __construct(private Connection $connection) {}

    public function find(Type $type, FileId $id): ?StoredFile
    {
        $lock = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        /** @var array{field: string, name: string, media_type: string, size: int|numeric-string, sha256: string, state: string, created_at: string, created_by: string}|false $row */
        $row = $this->connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE id = ?', TypeTableNames::files($type->definition->name)) . $lock, [$id->value]);

        return $row === false ? null : new StoredFile(
            $id,
            new FieldPath($row['field']),
            new FileFacts(new FileName($row['name']), new MediaType($row['media_type']), new FileSize((int) $row['size']), new FileHash($row['sha256'])),
            RegistryRow::authorship($row['created_by'], $row['created_at']),
            FileState::from($row['state']),
        );
    }

    public function add(Type $type, StoredFile $file): void
    {
        $this->connection->insert(TypeTableNames::files($type->definition->name), [
            'id' => $file->id->value,
            'field' => $file->field->value,
            'name' => $file->facts->name->value,
            'media_type' => $file->facts->mediaType->value,
            'size' => $file->facts->size->value,
            'sha256' => $file->facts->hash->value,
            'state' => $file->state->value,
            'created_at' => RegistryRow::moment($file->uploaded),
            'created_by' => $file->uploaded->by->value,
        ]);
    }

    public function save(Type $type, StoredFile $file): void
    {
        $this->connection->update(TypeTableNames::files($type->definition->name), ['state' => $file->state->value], ['id' => $file->id->value]);
    }
}
