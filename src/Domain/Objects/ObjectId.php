<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** A UUID of version 7, in either case and kept in lowercase. */
#[Transparent]
final readonly class ObjectId
{
    public const string PATTERN = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-7[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$';

    public string $value;

    public function __construct(
        #[Constraints(pattern: self::PATTERN)]
        string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1) {
            throw new ValueNotValid('The id of an object is a UUID of version 7.');
        }

        $this->value = strtolower($value);
    }
}
