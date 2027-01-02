<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Issuer\Port\IssuerReader;
use App\Application\Access\Issuer\Port\SignedTokens;
use App\Application\Access\RefusalReason;
use App\Domain\Access\Issuer\SignedTokenText;

final readonly class FindSignedAccess
{
    public function __construct(private SignedTokens $tokens, private IssuerReader $issuers, private CheckClaims $checkClaims) {}

    /** @throws AccessTokenRefused */
    public function __invoke(SignedTokenText $text): SignedAccess
    {
        $named = $this->tokens->named($text) ?? throw new AccessTokenRefused(RefusalReason::SignedTokenUnreadable);
        $opened = $this->issuers->find($named->issuer);
        $key = $opened?->issuer->keys->of($named->key);
        $claims = $this->tokens->signedWith($text, $key);

        return match (true) {
            $opened === null => throw new AccessTokenRefused(RefusalReason::IssuerUnknown),
            $key === null => throw new AccessTokenRefused(RefusalReason::KeyUnknown, issuer: $opened->issuer->name),
            $claims === null => throw new AccessTokenRefused(RefusalReason::SignatureWrong, issuer: $opened->issuer->name),
            default => ($this->checkClaims)($opened, $claims),
        };
    }
}
