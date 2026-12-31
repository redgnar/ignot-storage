<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\AccessTokenText;

final readonly class WithdrawAccessToken
{
    public function __construct(private WriteTransaction $transaction, private AccessTokenRepository $tokens) {}

    /**
     * Afterwards the token opens nothing, whether it did before or not.
     *
     * @throws WriteInterrupted
     */
    public function __invoke(AccessTokenText $text): void
    {
        $this->transaction->run(fn() => $this->tokens->remove($text->hash()));
    }
}
