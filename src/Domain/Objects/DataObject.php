<?php

declare(strict_types=1);

namespace App\Domain\Objects;

final class DataObject
{
    public function __construct(
        public readonly ObjectId $id,
        public private(set) RevisionNumber $revision,
        public private(set) ObjectContent $content,
        public readonly Authorship $created,
        public private(set) Authorship $changed,
    ) {}

    public static function create(ObjectId $id, ObjectContent $content, Authorship $authorship): self
    {
        return new self($id, new RevisionNumber(1), $content, $authorship, $authorship);
    }

    /** @return bool whether there was anything to change */
    public function change(ObjectContent $content, Authorship $authorship): bool
    {
        if ($this->content->equals($content)) {
            return false;
        }

        $this->revision = $this->revision->next();
        $this->content = $content;
        $this->changed = $authorship;

        return true;
    }
}
