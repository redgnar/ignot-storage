<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Exception\ValueNotValid;

/** Where the management door of a store is. */
final readonly class StoreAddress
{
    public string $value;

    public function __construct(string $value)
    {
        if (preg_match('~^https?://[^\s/?#@]+(/[^\s?#]*)?$~D', $value) !== 1) {
            throw new ValueNotValid('The address of a store is like "https://store.internal".');
        }

        $this->value = rtrim($value, '/');
    }
}
