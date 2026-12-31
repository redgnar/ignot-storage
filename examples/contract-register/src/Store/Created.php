<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** How many objects of a batch are new, and how many were left as they are in the store. */
final readonly class Created
{
    public function __construct(
        public int $new = 0,
        public int $left = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self($this->new + $other->new, $this->left + $other->left);
    }
}
