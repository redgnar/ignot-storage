<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

/** What is seen of a value behind a mask. */
enum MaskedPart
{
    case LastCharacters;
    case Year;
    case Nothing;
}
