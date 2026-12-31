<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Name;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** Where a simple field is in a type: "scan", or "items.photo". */
#[Transparent]
final readonly class FieldPath
{
    public const int MAX_LENGTH = 2 * Name::MAX_LENGTH + 1;

    private const string PATTERN = '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$';

    public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid('The path of a field is its name, after the name of the structure or the list it is in.');
        }
    }
}
