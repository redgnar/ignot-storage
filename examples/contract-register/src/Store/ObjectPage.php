<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class ObjectPage
{
    /** @param list<StoredObject> $objects */
    public function __construct(
        public array $objects,
        public ?string $next,
    ) {}
}
