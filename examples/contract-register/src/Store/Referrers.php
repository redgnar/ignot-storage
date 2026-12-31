<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** The objects of one type that point at another one with the same field, the first ten of them. */
final readonly class Referrers
{
    /** @param list<string> $ids */
    public function __construct(
        public ObjectType $type,
        public string $field,
        public string $onDelete,
        public array $ids,
    ) {}
}
