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

        if ($access === null
            || !$access->token->isValidAt($this->clock->now())
            || !$access->profile->isFilledBy($access->token->grant->values)
            || ($inAddress && $access->token->grant->only === null)
        ) {
            throw new AccessTokenRefused();
        }

        return new Reader($access->profile->types, $access->token->grant->values, $access->token->grant->only);
    }
}
