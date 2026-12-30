<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\FieldPath;

/** A file and the field it was uploaded for. Its bytes never change. */
final class StoredFile
{
    public function __construct(
        public readonly FileId $id,
        public readonly FieldPath $field,
        public readonly FileFacts $facts,
        public readonly Authorship $uploaded,
        public private(set) FileState $state,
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

    public function isStored(): bool
    {
        return $this->state === FileState::Stored;
    }
}
