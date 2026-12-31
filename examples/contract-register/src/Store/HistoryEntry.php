<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class HistoryEntry
{
    /** @param list<string> $fields those that got another value */
    public function __construct(
        public int $revision,
        public Change $changed,
        public string $operation,
        public array $fields,
        public ?int $restoredFrom,
        public bool $hasContent,
    ) {}
}
