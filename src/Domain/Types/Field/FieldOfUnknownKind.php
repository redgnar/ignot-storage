<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use Ingot\Attribute\Extras;

/** Judges what every field shares when the kind, and so the rest of the members, is unknown. */
final class FieldOfUnknownKind extends Field
{
    /** @var array<string, mixed> */
    #[Extras]
    public private(set) array $rest = [];
}
