<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;

/** @phpstan-type Row array{id: string, field: string, object_id: string|null, name: string, media_type: string, size: int|numeric-string, sha256: string, state: string, created_at: string, created_by: string, removed_at: string|null} */
final class FileRow
{
    /** @param Row $row */
    public static function read(array $row): StoredFile
    {
        return new StoredFile(
            new FileId($row['id']),
            new FieldPath($row['field']),
            new FileFacts(new FileName($row['name']), new MediaType($row['media_type']), new FileSize((int) $row['size']), new FileHash($row['sha256'])),
            RegistryRow::authorship($row['created_by'], $row['created_at']),
            FileState::from($row['state']),
            $row['object_id'] === null ? null : new ObjectId($row['object_id']),
            $row['removed_at'] === null ? null : new \DateTimeImmutable($row['removed_at'], new \DateTimeZone('UTC')),
        );
    }

    /** @return array<string, string|int|null> */
    public static function write(StoredFile $file): array
    {
        return [
            'id' => $file->id->value,
            'field' => $file->field->value,
            'object_id' => $file->object?->value,
            'name' => $file->facts->name->value,
            'media_type' => $file->facts->mediaType->value,
            'size' => $file->facts->size->value,
            'sha256' => $file->facts->hash->value,
            'state' => $file->state->value,
            'created_at' => RegistryRow::moment($file->uploaded),
            'created_by' => $file->uploaded->by->value,
            'removed_at' => $file->removed === null ? null : self::moment($file->removed),
        ];
    }

    public static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
