<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

final class StoreRefused extends \RuntimeException
{
    /** @param int $status what was answered */
    public function __construct(public readonly int $status, string $message, ?\Throwable $reason = null)
    {
        parent::__construct($message, previous: $reason);
    }

    public static function newer(string $name, \Throwable $reason): self
    {
        return new self(200, \sprintf('The store has something in "%s" this version of the command does not know. Take the command of the version the store has.', $name), $reason);
    }

    public static function another(int $status, string $request): self
    {
        return new self($status, \sprintf('%s: the answer is not one this version of the command knows. Is there a store at this address, and is the command as new as the store?', $request));
    }
}
