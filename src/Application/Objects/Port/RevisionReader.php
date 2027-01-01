<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\RevisionContent;
use App\Application\Objects\RevisionSummaries;
use App\Application\Objects\SeenRevision;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;

/** The revisions of the objects of a versioned type. */
interface RevisionReader
{
    /**
     * @return SeenRevision|null also null when it has no such content
     *
     * @throws TypeChangedMeanwhile
     */
    public function find(VisibleType $type, ObjectId $id, RevisionNumber $number, RevisionContent $content = RevisionContent::AsWritten): ?SeenRevision;

    /** @return RevisionNumber|null the last one that is a deletion */
    public function lastDeletion(Type $type, ObjectId $id): ?RevisionNumber;

    /**
     * Newest first, and one more than fits on the page, when there is one: it says that another page follows.
     *
     * @param RevisionNumber|null $before null to start from the newest
     */
    public function list(VisibleType $type, ObjectId $id, PageSize $size, ?RevisionNumber $before): RevisionSummaries;
}
