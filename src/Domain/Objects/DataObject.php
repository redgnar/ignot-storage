<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectEvents;
use App\Domain\Objects\Event\RevisionKept;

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
        $object->events[] = new ObjectCreated($authorship);

        if ($keepRevision) {
            $object->keepRevision();
        }

        return $object;
    }

    /** The same content changes nothing, but the state it finds can still become a kept revision. */
    public function change(ObjectContent $content, Authorship $authorship, bool $keepRevision): void
    {
        if (!$this->content->equals($content)) {
            $this->revision = $this->revision->next();
            $this->content = $content;
            $this->changed = $authorship;
            $this->revisionKept = false;
            $this->events[] = new ObjectChanged($authorship);
        }

        if ($keepRevision) {
            $this->keepRevision();
        }
    }

    /** Each event is given out once. */
    public function releaseEvents(): ObjectEvents
    {
        $events = new ObjectEvents(...$this->events);
        $this->events = [];

        return $events;
    }

    private function keepRevision(): void
    {
        if ($this->revisionKept) {
            return;
        }

        $this->revisionKept = true;
        $this->events[] = new RevisionKept(new ObjectRevision($this->revision, $this->content, $this->changed));
    }
}
