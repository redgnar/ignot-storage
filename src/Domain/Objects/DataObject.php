<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectDeleted;
use App\Domain\Objects\Event\ObjectErased;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectEvents;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Types\Field\FieldNames;

final class DataObject
{
    /** @var list<ObjectEvent> */
    private array $events = [];

    /** @param ObjectContent|null $content null when the object is deleted */
    public function __construct(
        public readonly ObjectId $id,
        public private(set) RevisionNumber $revision,
        public private(set) ?ObjectContent $content,
        public readonly Authorship $created,
        public private(set) Authorship $changed,
        public private(set) bool $erased = false,
    ) {}

    public static function create(ObjectId $id, ObjectContent $content, Authorship $authorship): self
    {
        $object = new self($id, new RevisionNumber(1), $content, $authorship, $authorship);
        $object->events[] = new ObjectCreated($authorship, $content->fieldsChangedSince(null));

        return $object;
    }

    /**
     * The same content changes nothing, whatever revision was expected: a write may be sent again.
     *
     * @param bool $restore whether it may bring a deleted object back. An erased one it never does
     *
     * @throws ObjectIsDeleted
     * @throws UnexpectedRevision
     */
    public function change(ObjectContent $content, Authorship $authorship, ?ExpectedRevision $expected = null, bool $restore = false): void
    {
        if ($this->content === null) {
            if (!$restore || $this->erased) {
                throw ObjectIsDeleted::of($this->id);
            }

            $expected?->check($this->revision);
            $this->events[] = new ObjectRestored($authorship, $this->replaceContent($content, $authorship), null, true);

            return;
        }

        if ($this->content->equals($content)) {
            return;
        }

        $expected?->check($this->revision);
        $this->events[] = new ObjectChanged($authorship, $this->replaceContent($content, $authorship));
    }

    /**
     * A change to the content of an earlier revision, and like any other it can be sent again. It brings a deleted object back.
     *
     * @throws RevisionWithoutContent
     * @throws UnexpectedRevision
     */
    public function restore(ObjectRevision $revision, Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        $content = $revision->content ?? throw RevisionWithoutContent::of($revision->number);

        if ($this->content?->equals($content) === true) {
            return;
        }

        $expected?->check($this->revision);
        $wasDeleted = $this->content === null;
        $this->events[] = new ObjectRestored($authorship, $this->replaceContent($content, $authorship), $revision->number, $wasDeleted);
    }

    /**
     * It can be sent again.
     *
     * @throws UnexpectedRevision
     */
    public function delete(Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        if ($this->content === null) {
            return;
        }

        $expected?->check($this->revision);
        $this->events[] = new ObjectDeleted($authorship, $this->removeContent($authorship));
    }

    /**
     * Deletes the object for good, also one that is already deleted. It can be sent again.
     *
     * @throws UnexpectedRevision
     */
    public function erase(Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        if ($this->erased) {
            return;
        }

        $expected?->check($this->revision);
        $this->erased = true;
        $this->events[] = new ObjectErased($authorship, $this->removeContent($authorship));
    }

    /** Whether it was created and not saved yet. */
    public function isNew(): bool
    {
        return ($this->events[0] ?? null) instanceof ObjectCreated;
    }

    /** Each event is given out once. */
    public function releaseEvents(): ObjectEvents
    {
        $events = new ObjectEvents(...$this->events);
        $this->events = [];

        return $events;
    }

    /** @return FieldNames those that got another value */
    private function replaceContent(ObjectContent $content, Authorship $authorship): FieldNames
    {
        $fields = $content->fieldsChangedSince($this->content);
        $this->content = $content;
        $this->advance($authorship);

        return $fields;
    }

    /** @return FieldNames those that had a value */
    private function removeContent(Authorship $authorship): FieldNames
    {
        $fields = $this->content?->fieldsChangedSince(null) ?? new FieldNames();
        $this->content = null;
        $this->advance($authorship);

        return $fields;
    }

    private function advance(Authorship $authorship): void
    {
        $this->revision = $this->revision->next();
        $this->changed = $authorship;
    }
}
