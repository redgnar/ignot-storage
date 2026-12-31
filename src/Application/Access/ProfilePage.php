<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\ProfileName;

final readonly class ProfilePage
{
    /** @param ProfileName|null $next the cursor of the next page, null on the last one */
    public function __construct(public ProfileSummaries $profiles, public ?ProfileName $next) {}
}
