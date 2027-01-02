<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer\Port;

use App\Application\Access\Issuer\NamedKey;
use App\Domain\Access\Issuer\Claims;
use App\Domain\Access\Issuer\IssuerKey;
use App\Domain\Access\Issuer\SignedTokenText;

interface SignedTokens
{
    /** Whether tokens signed with the key can be checked. */
    public function canCheckWith(IssuerKey $key): bool;

    /** @return NamedKey|null null when the token cannot be read, or does not say it */
    public function named(SignedTokenText $text): ?NamedKey;

    /**
     * @param IssuerKey|null $key null when there is none, which takes as long as a wrong one
     *
     * @return Claims|null null when it is not signed with this key and its algorithm
     */
    public function signedWith(SignedTokenText $text, ?IssuerKey $key): ?Claims;
}
