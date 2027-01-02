<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Issuer\FindSignedAccess;
use App\Application\Access\Port\AccessReader;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\Issuer\SignedTokenText;
use Psr\Clock\ClockInterface;

final readonly class FindReader
{
    public function __construct(private AccessReader $access, private FindSignedAccess $findSignedAccess, private ClockInterface $clock) {}

    /**
     * @param bool $inAddress whether the token was in the address, where only one for a file may be
     *
     * @throws AccessTokenRefused
     */
    public function __invoke(AccessTokenText|SignedTokenText $text, bool $inAddress): Reader
    {
        return $text instanceof SignedTokenText ? $this->signed($text, $inAddress) : $this->issued($text, $inAddress);
    }

    private function signed(SignedTokenText $text, bool $inAddress): Reader
    {
        if ($inAddress) {
            throw new AccessTokenRefused(RefusalReason::TokenInAddress);
        }

        $access = ($this->findSignedAccess)($text);

        return new Reader($access->grant->profile, $access->profile->types, $access->grant->values, issuer: $access->issuer);
    }

    private function issued(AccessTokenText $text, bool $inAddress): Reader
    {
        $access = $this->access->find($text->hash());

        if ($access === null) {
            throw new AccessTokenRefused(RefusalReason::TokenUnknown);
        }

        $grant = $access->token->grant;
        $reason = match (true) {
            !$access->token->isValidAt($this->clock->now()) => RefusalReason::TokenEnded,
            !$access->profile->isFilledBy($grant->values) => RefusalReason::ValueMissing,
            $inAddress && $grant->only === null => RefusalReason::TokenInAddress,
            default => null,
        };

        return $reason === null
            ? new Reader($grant->profile, $access->profile->types, $grant->values, $grant->only)
            : throw new AccessTokenRefused($reason, $grant->profile);
    }
}
