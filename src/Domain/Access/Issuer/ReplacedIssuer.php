<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\Domain\Objects\RevisionNumber;

/** What an issuer that is saved takes the place of. */
final readonly class ReplacedIssuer
{
    /** @param Issuer|null $issuer null when it cannot be understood any more */
    public function __construct(public RevisionNumber $revision, public ?Issuer $issuer) {}

    public function saysTheSameAs(Issuer $new): bool
    {
        // "==" would take 1 and "1" for the same value.
        return $this->issuer !== null && var_export(IssuerDocument::of($this->issuer), true) === var_export(IssuerDocument::of($new), true);
    }
}
