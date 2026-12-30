<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ChangeReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Types\TypeName;

final readonly class GetLatestChange
{
    public function __construct(private GetType $getType, private ChangeReader $changes) {}

    /**
     * The end of the changes of a type, for a reader that does not want the ones before it.
     *
     * @throws TypeNotFound
     */
    public function __invoke(TypeName $typeName): ChangePage
    {
        return new ChangePage(new ObjectChanges(), $this->changes->newest(($this->getType)($typeName)), false);
    }
}
