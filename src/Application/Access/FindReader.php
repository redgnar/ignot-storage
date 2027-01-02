<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Port\AccessReader;
use App\Domain\Access\AccessTokenText;
use Psr\Clock\ClockInterface;

final readonly class FindReader
{
    public function __construct(private AccessReader $access, private ClockInterface $clock) {}

    /**
     * @param bool $inAddress whether the token was in the address, where only one for a file may be
     *
     * @throws AccessTokenRefused
     */
    public function __invoke(AccessTokenText $text, bool $inAddress): Reader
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
            ? new Reader($grant->profile, $access->profile->types, $grant->values, $grant->only, $grant->actor)
            : throw new AccessTokenRefused($reason, $grant->profile);
    }
}
