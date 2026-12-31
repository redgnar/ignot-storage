<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Access\AccessTokenRepository;
use Psr\Clock\ClockInterface;

final readonly class RemoveEndedTokens
{
    public function __construct(private WriteTransaction $transaction, private AccessTokenRepository $tokens, private ClockInterface $clock) {}

    /**
     * @return int how many were removed
     *
     * @throws WriteInterrupted
     */
    public function __invoke(): int
    {
        return $this->transaction->run(fn(): int => $this->tokens->removeEnded($this->clock->now()));
    }
}
