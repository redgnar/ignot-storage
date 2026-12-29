<?php

declare(strict_types=1);

namespace App\Application\Types;

final readonly class TypePage
{
    /**
     * @param list<TypeSummary> $types
     * @param string|null $next the cursor of the next page, null on the last one
     */
    public function __construct(public array $types, public ?string $next) {}
}
