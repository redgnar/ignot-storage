<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** How a value is computed, as it was written. */
#[Transparent]
final readonly class FormulaText
{
    public const int MAX_LENGTH = 1000;

    public function __construct(
        #[Constraints(minLength: 1, maxLength: self::MAX_LENGTH)]
        public string $value,
    ) {
        if ($value === '' || mb_strlen($value, 'UTF-8') > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('A formula has 1 to %d characters.', self::MAX_LENGTH));
        }
    }
}
