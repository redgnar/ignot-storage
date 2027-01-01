<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Migrations\Migration;
use App\Domain\Types\TypeName;

final readonly class CheckedType
{
    /**
     * @param TablesFindings|null $findings null when somebody is changing the type
     * @param Migration|null $blocked the one that waits for somebody, while nobody can write to the type
     */
    public function __construct(public TypeName $name, public ?TablesFindings $findings, public ?Migration $blocked = null) {}
}
