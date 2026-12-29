<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectEvents;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Event\RevisionKept;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Types\Field\FieldNames;

final class DataObject
{
    /** @var list<ObjectEvent> */
    private array $events = [];

    /** @param bool $revisionKept whether the current state is one of the kept revisions */
    public function __construct(
        public readonly ObjectId $id,
        public private(set) RevisionNumber $revision,
        public private(set) ObjectContent $content,
        public readonly Authorship $created,
        public private(set) Authorship $changed,
        public private(set) bool $revisionKept,
    ) {}

    public static function create(ObjectId $id, ObjectContent $content, Authorship $authorship, bool $keepRevision): self
    {
        $object = new self($id, new RevisionNumber(1), $content, $authorship, $authorship, false);
        $object->events[] = new ObjectCreated($authorship, $content->fieldsChangedSince(null));

        if ($keepRevision) {
            $object->keepRevision();
        }

        return $object;
    }

    /**
     * The same content changes nothing, but the state it finds can still become a kept revision.
     * It is no surprise either, whatever revision was expected: a write may be sent again.
     *
     * @throws UnexpectedRevision
     */
    public function change(ObjectContent $content, Authorship $authorship, bool $keepRevision, ?ExpectedRevision $expected = null): void
    {
        if (!$this->content->equals($content)) {
            $expected?->check($this->revision);
            $this->events[] = new ObjectChanged($authorship, $this->replaceContent($content, $authorship));
        }

        if ($keepRevision) {
            $this->keepRevision();
        }
    }

    /**
     * A change to the content of a kept revision. The state it replaces is kept too, so it can be undone.
     *
     * @throws UnexpectedRevision
     */
    public function restore(ObjectRevision $revision, Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        if ($this->content->equals($revision->content)) {
            $this->keepRevision();

            return;
        }

        $expected?->check($this->revision);
        $this->keepRevision();
        $this->events[] = new ObjectRestored($authorship, $this->replaceContent($revision->content, $authorship));
        $this->keepRevision($revision->number);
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
        $this->revision = $this->revision->next();
        $this->content = $content;
        $this->changed = $authorship;
        $this->revisionKept = false;

        return $fields;
    }

    private function keepRevision(?RevisionNumber $restoredFrom = null): void
    {
        if ($this->revisionKept) {
            return;
        }

        $this->revisionKept = true;
        $this->events[] = new RevisionKept(new ObjectRevision($this->revision, $this->content, $this->changed, $restoredFrom));
    }
}
