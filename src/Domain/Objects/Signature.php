<?php

declare(strict_types=1);

namespace App\Domain\Objects;

/** Who changed a type or a profile, and when. */
final readonly class Signature
{
    /** @param CallerIdentity|null $by null when nobody said who they are */
    public function __construct(public ?CallerIdentity $by, public \DateTimeImmutable $at) {}
}
