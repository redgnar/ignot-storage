<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\TypeName;

final readonly class TypePage
{
    /** @param TypeName|null $next the cursor of the next page, null on the last one */
    public function __construct(public TypeSummaries $types, public ?TypeName $next) {}
}
