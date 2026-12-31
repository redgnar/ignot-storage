<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileNotAvailable;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;

/** A file, the field it was uploaded for, and the object that has it. Its bytes never change. */
final class StoredFile
{
    /** @param ObjectId|null $object null until an object names it */
    public function __construct(
        public readonly FileId $id,
        public readonly FieldPath $field,
        public readonly FileFacts $facts,
        public readonly Authorship $uploaded,
        public private(set) FileState $state,
        public private(set) ?ObjectId $object = null,
    ) {}

    public static function upload(FileId $id, FieldPath $field, FileFacts $facts, Authorship $uploaded): self
    {
        return new self($id, $field, $facts, $uploaded, FileState::Uploading);
    }

    /** @throws FileIdTaken when the id belongs to another file */
    public function uploadAgain(FieldPath $field, FileFacts $facts): void
    {
        if ($field->value !== $this->field->value || !$facts->equal($this->facts)) {
            throw FileIdTaken::of($this->id);
        }
    }

    /** All of its bytes are in the storage. */
    public function complete(): void
    {
        $this->state = FileState::Stored;
    }

    /**
     * It can be named again where it is, and moved within its field.
     *
     * @return bool false when the object has it already
     *
     * @throws FileNotAvailable
     */
    public function giveTo(ObjectId $object, FieldPath $field): bool
    {
        if (!$this->isStored()) {
            throw FileNotAvailable::notThere($this->id);
        }

        if ($this->object !== null && $this->object->value !== $object->value) {
            throw FileNotAvailable::ofAnotherObject($this->id);
        }

        if ($field->value !== $this->field->value) {
            throw FileNotAvailable::ofAnotherField($this->id, $this->field);
        }

        $isNew = $this->object === null;
        $this->object = $object;

        return $isNew;
    }

    public function isStored(): bool
    {
        return $this->state === FileState::Stored;
    }
}
