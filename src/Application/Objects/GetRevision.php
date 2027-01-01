<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\Selection\SelectedFields;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;

final readonly class GetRevision
{
    public function __construct(private VisibleTypes $types, private SelectionParser $selections, private RevisionReader $revisions) {}

    /**
     * @param string $select an empty one asks for every field. It is about the fields the type had when the revision was written
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws TypeNotVersioned
     * @throws RevisionNotFound
     * @throws TypeChangedMeanwhile
     */
    public function __invoke(Reader $reader, TypeName $typeName, ObjectId $id, RevisionNumber $number, string $select = '', RevisionContent $content = RevisionContent::AsWritten): RevisionView
    {
        $type = $this->types->versioned($reader, $typeName);

        $found = $this->revisions->find($type, $id, $number, $content) ?? throw RevisionNotFound::of($id, $number);
        $selection = $this->selections->parse($reader, $select, $found->fields === null ? $type : $type->withFieldsOf($found->fields));

        if ($selection->opensAny()) {
            throw new QueryNotValid(new QueryFinding('select', 'query.not_valid', 'A revision shows its own fields only.'));
        }

        return new RevisionView($id, $found->fields === null ? new SelectedFields() : $selection->fields, $found->revision, $found->hasMigrated);
    }
}
