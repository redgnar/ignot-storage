<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\ProfileNotFound;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;

final readonly class GetProfile
{
    public function __construct(private ProfileRepository $profiles) {}

    /** @throws ProfileNotFound */
    public function __invoke(ProfileName $name): Profile
    {
        return $this->profiles->find($name) ?? throw ProfileNotFound::named($name);
    }
}
