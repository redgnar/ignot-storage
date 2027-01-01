<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Type;

/** An object to be saved among others. */
final readonly class ChangedObject
{
    /** @param \Closure(): ?DataObject $find */
    private function __construct(public Type $type, public ObjectId $id, public bool $isNew, private \Closure $find) {}

    public static function of(Type $type, DataObject $object): self
    {
        return new self($type, $object->id, $object->isNew(), static fn(): DataObject => $object);
    }

    /**
     * One that is there, and is not changed before its turn comes: the contents of many would not fit in the memory together.
     *
     * @param \Closure(): ?DataObject $change null when there is nothing to change any more
     */
    public static function later(Type $type, ObjectId $id, \Closure $change): self
    {
        return new self($type, $id, false, $change);
    }

    public function object(): ?DataObject
    {
        return ($this->find)();
    }
}
