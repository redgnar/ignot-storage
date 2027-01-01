<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Port;

use App\Domain\Types\Type;

/** How much there is. It counts no further than it is asked to, so that nobody waits for it. */
interface StoredAmounts
{
    public function objects(Type $type, int $most): int;

    public function tokensEndedBefore(\DateTimeImmutable $moment, int $most): int;
}
