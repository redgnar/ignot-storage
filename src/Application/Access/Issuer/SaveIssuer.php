<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;
use App\Domain\Access\Issuer\IssuerRules;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;
use Psr\Clock\ClockInterface;

final readonly class SaveIssuer
{
    public function __construct(private CheckIssuer $checkIssuer, private WriteTransaction $transaction, private IssuerRepository $issuers, private ClockInterface $clock) {}

    /**
     * The same issuer changes nothing, whatever revision was expected: it may be sent again.
     *
     * @throws IssuerNotValid with everything that is wrong
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(IssuerName $name, IssuerDocument $document, CallerIdentity $caller, ?ExpectedRevision $expected = null): SavedIssuer
    {
        return $this->transaction->run(function () use ($name, $document, $caller, $expected): SavedIssuer {
            $findings = IssuerRules::check($document)->merge(($this->checkIssuer)($name, $document));

            if (!$findings->isEmpty()) {
                throw new IssuerNotValid($findings);
            }

            $replaced = $this->issuers->replaced($name);
            $issuer = $document->named($name, $replaced?->revision->next() ?? new RevisionNumber(1), new Authorship($caller, $this->clock->now()));

            if ($replaced?->saysTheSameAs($issuer) === true) {
                return new SavedIssuer(false, $replaced->revision);
            }

            $expected?->check($replaced?->revision);
            $replaced === null ? $this->issuers->add($issuer) : $this->issuers->save($issuer);

            return new SavedIssuer($replaced === null, $issuer->revision);
        });
    }
}
