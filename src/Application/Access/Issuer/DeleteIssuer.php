<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Access\Issuer\Exception\IssuerNotFound;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;

final readonly class DeleteIssuer
{
    public function __construct(private WriteTransaction $transaction, private IssuerRepository $issuers) {}

    /**
     * Its tokens open nothing afterwards.
     *
     * @throws IssuerNotFound so that a mistyped name does not look like trust that was taken away
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(IssuerName $name, ?ExpectedRevision $expected = null): void
    {
        $this->transaction->run(function () use ($name, $expected): void {
            $present = $this->issuers->replaced($name) ?? throw IssuerNotFound::named($name);
            $expected?->check($present->revision);
            $this->issuers->remove($name);
        });
    }
}
