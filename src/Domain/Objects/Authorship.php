<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/** Who wrote, and when. */
final readonly class Authorship
{
    public function __construct(public CallerIdentity $by, public \DateTimeImmutable $at) {}
}
