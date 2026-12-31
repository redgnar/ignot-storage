<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\ProfileName;
use App\Domain\Types\Description;

final readonly class ProfileSummary
{
    public function __construct(public ProfileName $name, public Description $description) {}
}
