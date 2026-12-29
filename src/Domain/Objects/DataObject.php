<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectEvents;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Exception\UnexpectedRevision;

final class DataObject
{
    /** @var list<ObjectEvent> */
    private array $events = [];

    public function __construct(
        public readonly ObjectId $id,
        public private(set) RevisionNumber $revision,
        public private(set) ObjectContent $content,
        public readonly Authorship $created,
        public private(set) Authorship $changed,
    ) {}

    public static function create(ObjectId $id, ObjectContent $content, Authorship $authorship): self
    {
        $object = new self($id, new RevisionNumber(1), $content, $authorship, $authorship);
        $object->events[] = new ObjectCreated($authorship);

        return $object;
    }

    /**
     * The same content changes nothing, whatever revision was expected: a write may be sent again.
     *
     * @throws UnexpectedRevision
     */
    public function change(ObjectContent $content, Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        if ($this->content->equals($content)) {
            return;
        }

        $expected?->check($this->revision);
        $this->replaceContent($content, $authorship);
        $this->events[] = new ObjectChanged($authorship);
    }

    /**
     * A change to the content of an earlier revision, and like any other it can be sent again.
     *
     * @throws UnexpectedRevision
     */
    public function restore(ObjectRevision $revision, Authorship $authorship, ?ExpectedRevision $expected = null): void
    {
        if ($this->content->equals($revision->content)) {
            return;
        }

        $expected?->check($this->revision);
        $this->replaceContent($revision->content, $authorship);
        $this->events[] = new ObjectRestored($authorship, $revision->number);
    }

    /** Each event is given out once. */
    public function releaseEvents(): ObjectEvents
    {
        $events = new ObjectEvents(...$this->events);
        $this->events = [];

        return $events;
    }

    private function replaceContent(ObjectContent $content, Authorship $authorship): void
    {
        $this->revision = $this->revision->next();
        $this->content = $content;
        $this->changed = $authorship;
    }
}
