<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class Change
{
    public function __construct(
        public \DateTimeImmutable $at,
        public string $by,
    ) {}
}
