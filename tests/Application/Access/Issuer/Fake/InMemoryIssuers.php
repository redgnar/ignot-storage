<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer\Fake;

use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;
use App\Domain\Access\Issuer\ReplacedIssuer;

final class InMemoryIssuers implements IssuerRepository
{
    /** @var array<string, Issuer> */
    private array $issuers = [];

    public function find(IssuerName $name): ?Issuer
    {
        return $this->issuers[$name->value] ?? null;
    }

    public function replaced(IssuerName $name): ?ReplacedIssuer
    {
        $issuer = $this->find($name);

        return $issuer === null ? null : new ReplacedIssuer($issuer->revision, $issuer);
    }

    public function calledSo(IssuerIdentifier $identifier): ?IssuerName
    {
        return array_find($this->issuers, static fn(Issuer $issuer): bool => $issuer->identifier->value === $identifier->value)?->name;
    }

    public function add(Issuer $issuer): void
    {
        \assert(!isset($this->issuers[$issuer->name->value]));
        $this->issuers[$issuer->name->value] = $issuer;
    }

    public function save(Issuer $issuer): void
    {
        \assert(isset($this->issuers[$issuer->name->value]));
        $this->issuers[$issuer->name->value] = $issuer;
    }

    public function remove(IssuerName $name): void
    {
        unset($this->issuers[$name->value]);
    }
}
