<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;

final readonly class GetRevision
{
    public function __construct(private GetVersionedType $getType, private RevisionReader $revisions) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws RevisionNotFound also for one that was not kept
     */
    public function __invoke(TypeName $typeName, ObjectId $id, RevisionNumber $number): RevisionView
    {
        $type = ($this->getType)($typeName);

        return new RevisionView($id, $type->definition->fields, $this->revisions->find($type, $id, $number) ?? throw RevisionNotFound::of($id, $number));
    }
}
