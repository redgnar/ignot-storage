<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Access\Issuer\Exception\IssuerNotFound;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;

final readonly class GetIssuer
{
    public function __construct(private IssuerRepository $issuers) {}

    /** @throws IssuerNotFound */
    public function __invoke(IssuerName $name): Issuer
    {
        return $this->issuers->find($name) ?? throw IssuerNotFound::named($name);
    }
}
