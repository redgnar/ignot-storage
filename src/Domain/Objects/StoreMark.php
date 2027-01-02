<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;

/** Tells a store that was brought back from a copy from what it was before: both gave out the same numbers. */
final readonly class StoreMark
{
    public const string PATTERN = '[0-9a-f]{8}';

    public function __construct(public string $value)
    {
        if (preg_match('/^' . self::PATTERN . '$/D', $value) !== 1) {
            throw new ValueNotValid('The mark of a store has 8 hexadecimal digits.');
        }
    }

    public static function random(): self
    {
        return new self(bin2hex(random_bytes(4)));
    }

    public function equals(?self $other): bool
    {
        return $this->value === $other?->value;
    }
}
