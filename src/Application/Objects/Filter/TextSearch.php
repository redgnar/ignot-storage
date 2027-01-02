<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\LocatedField;
use App\Domain\Types\Value\FoldedText;

/** Asks whether a text has another one in it, in any case and with any accents. */
final readonly class TextSearch implements ObjectFilter
{
    /** @param bool $contains false for objects without it, also those without any text */
    public function __construct(public LocatedField $field, public FoldedText $part, public bool $contains) {}
}
