<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** An object as it is to be saved, and the revision that was decided on. */
final readonly class Decided
{
    public function __construct(
        public NewObject $object,
        public int $revision,
    ) {}
}
