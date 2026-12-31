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
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\TypeName;

final readonly class GetLatestChange
{
    public function __construct(private VisibleTypes $types, private ChangeReader $changes) {}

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
        return new ChangePage(new ObjectChanges(), $this->changes->newest($this->types->withChanges($reader, $typeName)), false);
    }
}
