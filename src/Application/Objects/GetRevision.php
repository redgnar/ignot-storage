<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;

final readonly class GetRevision
{
    public function __construct(private GetVersionedType $getType, private SelectionParser $selections, private RevisionReader $revisions) {}

    /**
     * @param string $select an empty one asks for every field
     *
     * @throws TypeNotFound
     * @throws QueryNotValid
     * @throws TypeNotVersioned
     * @throws RevisionNotFound
     */
    public function __invoke(TypeName $typeName, ObjectId $id, RevisionNumber $number, string $select = ''): RevisionView
    {
        $type = ($this->getType)($typeName);

        $selection = $this->selections->parse($select, $type);

        if ($selection->opensAny()) {
            throw new QueryNotValid(new QueryFinding('select', 'query.not_valid', 'A revision shows its own fields only.'));
        }

        return new RevisionView($id, $selection->fields, $this->revisions->find($type, $id, $number) ?? throw RevisionNotFound::of($id, $number));
    }
}
