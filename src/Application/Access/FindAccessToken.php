<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\AccessTokenText;
use Psr\Clock\ClockInterface;

final readonly class FindAccessToken
{
    public function __construct(private AccessTokenRepository $tokens, private ClockInterface $clock) {}

    /** @throws AccessTokenRefused when it ended, was withdrawn or never existed */
    public function __invoke(AccessTokenText $text): AccessToken
    {
        $token = $this->tokens->find($text->hash());

        return $token?->isValidAt($this->clock->now()) === true ? $token : throw new AccessTokenRefused();
    }
}
