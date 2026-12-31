<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class ObjectPage
{
    /** @param list<StoredObject> $objects */
    public function __construct(
        public array $objects,
        public ?string $next,
        public bool $beginsAgain = false,
    ) {}

    /** When the page that was asked for is not there any more. */
    public function fromTheBeginning(): self
    {
        return new self($this->objects, $this->next, true);
    }
}
