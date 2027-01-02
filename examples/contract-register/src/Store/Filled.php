<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** How many objects of a batch are in the store as they were made up, and how many were left as somebody has changed or deleted them. */
final readonly class Filled
{
    public function __construct(
        public int $there = 0,
        public int $left = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self($this->there + $other->there, $this->left + $other->left);
    }
}
