<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class Restored
{
    /** @param list<LeftOut> $leftOut */
    public function __construct(
        public int $revision,
        public array $leftOut,
    ) {}
}
