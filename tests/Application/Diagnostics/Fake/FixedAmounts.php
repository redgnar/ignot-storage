<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Fake;

use App\Application\Diagnostics\Port\StoredAmounts;
use App\Domain\Types\Type;

final class FixedAmounts implements StoredAmounts
{
    public int $objects = 1_000_000;

    /** @var list<\DateTimeImmutable> when each token ends */
    public array $tokens = [];

    public function objects(Type $type, int $most): int
    {
        return min($this->objects, $most);
    }

    public function tokensEndedBefore(\DateTimeImmutable $moment, int $most): int
    {
        return min($most, \count(array_filter($this->tokens, static fn(\DateTimeImmutable $end): bool => $end < $moment)));
    }
}
