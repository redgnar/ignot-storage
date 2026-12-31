<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

/** There is a value, and this is all that is known of it. */
final readonly class MaskedValue extends FieldValue
{
    /** @param string|null $part null when nothing of it is shown */
    public function __construct(private ?string $part) {}

    /** The values behind two equal masks can differ. */
    public function equals(FieldValue $other): bool
    {
        return false;
    }

    public function toJson(): ?string
    {
        return $this->part;
    }
}
