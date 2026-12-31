<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Objects\CallerIdentity;

/** What a token stands for. Whoever holds it can change none of it. */
final readonly class AccessGrant
{
    /** @param CallerIdentity $actor who reads, in the words of the application that asked */
    public function __construct(
        public ProfileName $profile,
        public GivenValues $values,
        public CallerIdentity $actor,
        public ?FileScope $only = null,
    ) {}
}
