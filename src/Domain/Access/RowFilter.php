<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** Which objects can be reached, as an expression. Blank, it could be taken for no condition at all. */
#[Transparent]
final readonly class RowFilter
{
    private const string PATTERN = '\S';

    public function __construct(
        #[Constraints(pattern: self::PATTERN)]
        public string $expression,
    ) {
        if (preg_match('/' . self::PATTERN . '/', $expression) !== 1) {
            throw new ValueNotValid('A filter of a profile says something. Without a condition, there is no filter.');
        }
    }
}
