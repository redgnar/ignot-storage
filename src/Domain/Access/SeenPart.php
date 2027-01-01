<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\MaskedPart;

/** How much of a field is seen. */
final readonly class SeenPart
{
    /** @param MaskedPart $masked what is left of it when it is masked */
    public function __construct(public Visibility $visibility, public MaskedPart $masked = MaskedPart::Nothing) {}

    public function showsMoreThan(self $other): bool
    {
        // The end of a text and the year of a date are two parts of a value, and neither is more than the other.
        return $this->visibility->showsMoreThan($other->visibility)
            || ($this->visibility === Visibility::Mask && $this->visibility === $other->visibility && $this->masked !== MaskedPart::Nothing && $this->masked !== $other->masked);
    }
}
