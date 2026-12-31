<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Who the store is told that writes. */
final readonly class Caller
{
    public function __construct(public string $identity)
    {
        if (preg_match('/^[\x21-\x7e]{1,200}$/D', $identity) !== 1) {
            throw new \InvalidArgumentException('A caller is 1 to 200 printable ASCII characters.');
        }
    }
}
