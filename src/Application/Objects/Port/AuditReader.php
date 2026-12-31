<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\AuditEntries;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;

/** The audit of the objects of an audited type. */
interface AuditReader
{
    /**
     * Newest first, and one more than fits on the page, when there is one: it says that another page follows.
     *
     * @param ChangeNumber|null $before null to start from the newest
     */
    public function list(VisibleType $type, ObjectId $id, PageSize $size, ?ChangeNumber $before): AuditEntries;
}
