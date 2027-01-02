<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\StoreMarks;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\TypeName;

final readonly class GetLatestChange
{
    public function __construct(private VisibleTypes $types, private StoreMarks $marks, private ChangeReader $changes) {}

    /**
     * The end of the changes of a type, for a reader that does not want the ones before it.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ChangesNotReadable
     */
    public function __invoke(Reader $reader, TypeName $typeName): ChangePage
    {
        // What is told last is asked first: if it changes in between, the next request is refused.
        $type = $this->types->withChanges($reader, $typeName)->type;
        $mark = $this->marks->current();
        $newest = $this->changes->newest($type);

        return new ChangePage(new ObjectChanges(), $newest === null ? null : new ChangePosition($mark, $type->version->major, $newest), false);
    }
}
