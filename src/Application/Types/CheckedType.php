<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\TypeName;

final readonly class CheckedType
{
    /** @param TablesFindings|null $findings null when somebody is changing the type */
    public function __construct(public TypeName $name, public ?TablesFindings $findings) {}
}
