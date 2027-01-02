<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer\Fake;

use App\Application\Access\Issuer\OpenedIssuer;
use App\Application\Access\Issuer\Port\IssuerReader;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Tests\Application\Access\Fake\InMemoryProfiles;

final readonly class InMemoryIssuerReader implements IssuerReader
{
    public function __construct(private InMemoryIssuers $issuers, private InMemoryProfiles $profiles) {}

    public function find(IssuerIdentifier $identifier): ?OpenedIssuer
    {
        $name = $this->issuers->calledSo($identifier);
        $issuer = $name === null ? null : $this->issuers->find($name);

        return $issuer === null ? null : new OpenedIssuer($issuer, fn(ProfileName $profile): ?Profile => $issuer->profiles->named($profile->value) === null ? null : $this->profiles->find($profile));
    }
}
