<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class ChoiceOption
{
    public const int MAX_LENGTH = 64;

    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new ValueNotValid(\sprintf('An option has 1 to %d characters and no control characters.', self::MAX_LENGTH));
        }
    }

    public static function isValid(string $value): bool
    {
        return preg_match(\sprintf('/^\P{Cc}{1,%d}$/Du', self::MAX_LENGTH), $value) === 1;
    }
}
