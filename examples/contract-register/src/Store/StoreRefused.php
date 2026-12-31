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

    /** @return list<string> in the words of the store */
    public function reasons(): array
    {
        $problem = json_decode($this->answer, true);
        $problem = \is_array($problem) ? $problem : [];
        $errors = \is_array($problem['errors'] ?? null) ? $problem['errors'] : [];

        return array_values(array_filter([...array_map(static fn(mixed $error): mixed => \is_array($error) ? $error['message'] ?? null : null, $errors), ...$errors === [] ? [$problem['detail'] ?? null] : []], is_string(...)));
    }
}
