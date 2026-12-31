<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\Exception\FileNotAvailable;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;

/** A file, the field it was uploaded for, and the object that has it. Its bytes never change. */
final class StoredFile
{
    /** Longer than any storage takes for the bytes. */
    private const string LONGEST_UPLOAD = '2 hours';

    /**
     * @param ObjectId|null $object null until an object names it
     * @param \DateTimeImmutable|null $removed since when nobody can have it, or name it when its field went
     */
    public function __construct(
        public readonly FileId $id,
        public readonly FieldPath $field,
        public readonly FileFacts $facts,
        public private(set) Authorship $uploaded,
        public private(set) FileState $state,
        public private(set) ?ObjectId $object = null,
        public private(set) ?\DateTimeImmutable $removed = null,
    ) {}

    public static function upload(FileId $id, FieldPath $field, FileFacts $facts, Authorship $uploaded): self
    {
        return new self($id, $field, $facts, $uploaded, FileState::Uploading);
    }

    /**
     * Gives it new time to be named by an object.
     *
     * @throws FileIdTaken when the id belongs to another file
     * @throws FileIsRemoved
     */
    public function uploadAgain(FieldPath $field, FileFacts $facts, Authorship $again): void
    {
        $this->refuseIfRemoved();

        if ($field->value !== $this->field->value || !$facts->equal($this->facts)) {
            throw FileIdTaken::of($this->id);
        }

        if ($this->object === null) {
            $this->uploaded = $again;
        }
    }

    /**
     * All of its bytes are in the storage.
     *
     * @throws FileIsRemoved
     */
    public function complete(): void
    {
        $this->refuseIfRemoved();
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

    /** @return bool whether it is removed now, because no object had named it before that time */
    public function abandon(\DateTimeImmutable $uploadedBefore, \DateTimeImmutable $now): bool
    {
        if ($this->isRemoved() || $this->object !== null || $this->uploaded->at >= $uploadedBefore) {
            return false;
        }

        $this->state = FileState::Removing;
        $this->removed = $now;

        return true;
    }

    /** @return bool false while bytes can still be on their way, which would come back after a purge */
    public function canBePurged(\DateTimeImmutable $now): bool
    {
        return $this->isRemoved() && $this->uploaded->at < $now->modify('-' . self::LONGEST_UPLOAD);
    }

    public function isStored(): bool
    {
        return $this->state === FileState::Stored;
    }

    public function isRemoved(): bool
    {
        return $this->state === FileState::Removing;
    }

    /** @throws FileIsRemoved */
    private function refuseIfRemoved(): void
    {
        if ($this->isRemoved() || $this->state === FileState::Left) {
            throw FileIsRemoved::of($this->id);
        }
    }
}
