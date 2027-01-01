<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Objects of one type that a restoration did not bring back, or not as they were, for one reason. */
final readonly class LeftOut
{
    /**
     * @param ObjectType|null $type null when it is not known what else was deleted
     * @param list<string> $ids
     */
    public function __construct(
        public ?ObjectType $type,
        public array $ids,
        public string $code,
    ) {}

    /** Whether it comes back when that is asked for. */
    public function canFollow(): bool
    {
        return \in_array($this->code, ['restore.not_asked', 'restore.reference_not_asked'], true);
    }
}
