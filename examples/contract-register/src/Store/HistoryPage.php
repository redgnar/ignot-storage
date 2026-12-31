<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class HistoryPage
{
    /** @param list<HistoryEntry> $entries the newest first */
    public function __construct(
        public array $entries,
        public ?int $nextRevision,
        public ?int $nextChange,
    ) {}
}
