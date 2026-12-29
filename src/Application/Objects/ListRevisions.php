<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\RevisionReader;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;

final readonly class ListRevisions
{
    public function __construct(private GetVersionedType $getType, private RevisionReader $revisions, private ObjectReader $objects) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws ObjectNotFound
     */
    public function __invoke(TypeName $typeName, ObjectId $id, PageSize $size, ?RevisionNumber $cursor): RevisionPage
    {
        $type = ($this->getType)($typeName);
        $found = $this->revisions->list($type, $id, $size, $cursor);

        // An object can exist without a kept revision.
        if (\count($found) === 0 && \count($this->objects->read(ObjectQuery::one($type, $id))) === 0) {
            throw ObjectNotFound::of($typeName, $id);
        }

        $page = $found->first($size);

        return new RevisionPage($page, \count($found) > \count($page) ? $page->last()?->number : null);
    }
}
