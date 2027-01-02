<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

/** What an issuer has signed. */
final readonly class Claims
{
    /** @param array<array-key, mixed> $claims by their names, with moments as dates and the audiences as a list */
    public function __construct(#[\SensitiveParameter] private array $claims) {}

    /** @return mixed null when it is not there */
    public function of(ClaimName $name): mixed
    {
        return $this->claims[$name->value] ?? null;
    }

    public function has(ClaimName $name): bool
    {
        return \array_key_exists($name->value, $this->claims);
    }
}
