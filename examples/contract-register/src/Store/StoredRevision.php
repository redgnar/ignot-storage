<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class StoredRevision
{
    /** @param array<string, mixed>|null $content null after a deletion or an erasure */
    public function __construct(
        public int $revision,
        public Change $changed,
        public ?int $restoredFrom,
        public ?array $content,
        public bool $hasMigrated = false,
    ) {}
}
