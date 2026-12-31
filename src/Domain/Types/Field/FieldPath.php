<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Name;

/** Where a simple field is in a type: "scan", or "items.photo". */
final readonly class FieldPath
{
    public const int MAX_LENGTH = 2 * Name::MAX_LENGTH + 1;

    public function __construct(public string $value)
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid('The path of a field is its name, after the name of the structure or the list it is in.');
        }
    }
}
