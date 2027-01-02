<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Fake;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\Access\ProfileSummaries;
use App\Application\Access\ProfileSummary;
use App\Application\PageSize;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\Profiles;
use App\Domain\Access\ReplacedProfile;
use App\Domain\Types\TypeName;

final class InMemoryProfiles implements ProfileCatalogue, ProfileRepository
{
    /** @var array<string, Profile> */
    private array $profiles = [];

    public function __construct(private readonly InMemoryTokens $tokens) {}

    public function find(ProfileName $name): ?Profile
    {
        return $this->profiles[$name->value] ?? null;
    }

    public function withRuleFor(TypeName $type): Profiles
    {
        ksort($this->profiles, \SORT_STRING);

        return new Profiles(...array_filter(array_values($this->profiles), static fn(Profile $profile): bool => $profile->types->of($type) !== null));
    }

    public function hold(ProfileName $name): ?Profile
    {
        return $this->find($name);
    }

    public function replaced(ProfileName $name): ?ReplacedProfile
    {
        $profile = $this->find($name);

        return $profile === null ? null : new ReplacedProfile($profile->revision, $profile);
    }

    public function add(Profile $profile): void
    {
        $this->profiles[$profile->name->value] = $profile;
    }

    public function save(Profile $profile): void
    {
        $this->profiles[$profile->name->value] = $profile;
    }

    public function remove(ProfileName $name): bool
    {
        $there = isset($this->profiles[$name->value]);
        unset($this->profiles[$name->value]);
        $this->tokens->removeOf($name);

        return $there;
    }

    public function list(PageSize $size, ?ProfileName $after): ProfileSummaries
    {
        ksort($this->profiles, \SORT_STRING);
        $found = array_filter($this->profiles, static fn(Profile $profile): bool => $after === null || $profile->name->value > $after->value);

        return new ProfileSummaries(...array_map(
            static fn(Profile $profile): ProfileSummary => new ProfileSummary($profile->name, $profile->description),
            \array_slice(array_values($found), 0, $size->value + 1),
        ));
    }
}
