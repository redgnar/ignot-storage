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

    /** One whose name nobody has. When somebody was faster, the work of the transaction begins again. */
    public function add(Issuer $issuer): void;

    /** Replaces the one of the same name, which replaced() has found. */
    public function save(Issuer $issuer): void;

    public function remove(IssuerName $name): void;
}
