<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Lookups;

/** All lookups a type has from now on. */
final readonly class LookupsDocument
{
    public function __construct(public Lookups $lookups) {}
}
