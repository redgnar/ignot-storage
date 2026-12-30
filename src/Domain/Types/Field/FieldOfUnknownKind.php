<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\SimpleValue;
use Ingot\Attribute\Extras;
use Ingot\Tree\JsonNode;

/** Judges what every field shares when the kind, and so the rest of the members, is unknown. */
final class FieldOfUnknownKind extends SimpleField
{
    /** @var array<string, mixed> */
    #[Extras]
    public private(set) array $rest = [];

    public function read(JsonNode $json): SimpleValue
    {
        throw new \LogicException('A field of an unknown kind has no values.');
    }
}
