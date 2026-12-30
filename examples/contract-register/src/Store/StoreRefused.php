<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final class StoreRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $request,
        public readonly int $status,
        public readonly string $answer,
    ) {
        parent::__construct(\sprintf('%s: %d %s', $request, $status, $answer));
    }
}
