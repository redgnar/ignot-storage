<?php

declare(strict_types=1);

namespace App\Application\Objects;

final readonly class ObjectPage
{
    /** @param string|null $next the cursor of the next page, null on the last one */
    public function __construct(public ShownObjects $objects, public ?string $next) {}
}
