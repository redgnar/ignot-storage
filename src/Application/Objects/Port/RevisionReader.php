<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\RevisionSummaries;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;

/** The revisions of the objects of a versioned type. */
interface RevisionReader
{
    public function find(VisibleType $type, ObjectId $id, RevisionNumber $number): ?ObjectRevision;

    /**
     * Newest first, and one more than fits on the page, when there is one: it says that another page follows.
     *
     * @param RevisionNumber|null $before null to start from the newest
     */
    public function list(VisibleType $type, ObjectId $id, PageSize $size, ?RevisionNumber $before): RevisionSummaries;
}
