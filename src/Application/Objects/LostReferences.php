<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKeys;

/** An object that lost references in a deletion and was not changed since. */
final readonly class LostReferences
{
    /** @param ObjectKeys $targets those that are there again, or come back */
    public function __construct(public PastChange $change, public ObjectKeys $targets) {}
}
