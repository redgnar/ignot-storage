<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

interface IssuerRepository
{
    public function find(IssuerName $name): ?Issuer;

    /** What save() would replace. Until the end of the transaction nobody else does. */
    public function replaced(IssuerName $name): ?ReplacedIssuer;

    /** Who has it already. */
    public function calledSo(IssuerIdentifier $identifier): ?IssuerName;

    /** Replaces the one of the same name. */
    public function save(Issuer $issuer): void;

    public function remove(IssuerName $name): void;
}
