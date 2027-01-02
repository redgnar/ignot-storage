<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\ProfileName;
use App\Domain\Objects\Signature;
use App\Domain\Types\Description;

final readonly class ProfileSummary
{
    /** @param Signature|null $changed null when it was saved before anybody kept it */
    public function __construct(public ProfileName $name, public Description $description, public ?Signature $changed) {}
}
