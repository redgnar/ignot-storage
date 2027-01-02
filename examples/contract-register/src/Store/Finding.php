<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Something wrong with an object, at a JSON Pointer into its content. */
final readonly class Finding
{
    /** @param string|null $taken the id of the contract that has the value */
    public function __construct(
        public string $pointer,
        public string $message,
        public ?string $taken = null,
    ) {}

    /** "/phones/0/number" as "phones 1 number". */
    public function place(): string
    {
        $names = array_map(static fn(string $name): string => ctype_digit($name) ? (string) ((int) $name + 1) : $name, explode('/', ltrim($this->pointer, '/')));

        return str_replace('_', ' ', implode(' ', $names));
    }
}
