<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Files\Exception\FileNotFound;
use App\Application\Files\Port\FileReader;
use App\Application\Files\Port\FileStorage;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Access\FileScope;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\FileId;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\FileValue;

final readonly class DownloadFile
{
    public function __construct(private VisibleTypes $types, private ObjectReader $objects, private FileReader $files, private FileStorage $storage) {}

    /**
     * Also a file that only an earlier revision names.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws AccessTokenRefused
     * @throws FileIsRemoved
     * @throws FileNotFound also for one that no object has yet, and for any but the one a token is for
     */
    public function __invoke(Reader $reader, TypeName $typeName, FileId $id): FileDownload
    {
        if ($reader->only !== null && $reader->only->type->value !== $typeName->value) {
            throw FileNotFound::of($typeName, $id);
        }

        $type = $this->types->withFiles($reader, $typeName);

        if ($reader->only !== null && !$this->isTheOne($type, $reader->only, $id)) {
            throw FileNotFound::of($typeName, $id);
        }

        $file = $type->type->definition->fields->haveFiles() ? $this->files->find($type, $id) : null;

        if ($file?->object === null) {
            throw FileNotFound::of($typeName, $id);
        }

        if ($file->isRemoved()) {
            throw FileIsRemoved::of($id);
        }

        return new FileDownload($file->facts, fn(): FileContent => $this->storage->read($typeName, $id));
    }

    /** Whether the object has it in that field now. */
    private function isTheOne(VisibleType $type, FileScope $only, FileId $id): bool
    {
        $field = LocatedField::find($type->type->definition->fields, $only->file->value);

        if (!$field instanceof LocatedField) {
            return false;
        }

        $object = $this->objects->read(ObjectQuery::one($type, $only->object, new Fields($field->part ?? $field->field)))->last();
        $value = $object === null ? null : $field->valueIn($object->content);

        return $value instanceof FileValue && $value->id->value === $id->value;
    }
}
