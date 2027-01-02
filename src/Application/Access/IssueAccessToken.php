<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\Domain\Access\Exception\AccessTokenRequestNotValid;
use App\Domain\Access\ProfileRepository;
use Psr\Clock\ClockInterface;

final readonly class IssueAccessToken
{
    public function __construct(
        private WriteTransaction $transaction,
        private ProfileRepository $profiles,
        private CheckAccessTokenRequest $check,
        private AccessTokenRepository $tokens,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AccessTokenRequestNotValid with everything that is wrong
     * @throws WriteInterrupted
     */
    public function __invoke(AccessTokenRequestDocument $request, TrustedCaller $caller): IssuedToken
    {
        return $this->transaction->run(function () use ($request, $caller): IssuedToken {
            $findings = ($this->check)($request, $caller, $this->profiles->hold($request->profile));

            if (!$findings->isEmpty()) {
                throw new AccessTokenRequestNotValid($findings);
            }

            $text = AccessTokenText::random();
            $token = AccessToken::issue($text->hash(), $request->grant(), $request->validFor, $this->clock->now());
            $this->tokens->add($token);

            return new IssuedToken($text, $token->endsAt);
        });
    }
}
