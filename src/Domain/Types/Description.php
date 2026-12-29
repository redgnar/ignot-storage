<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class Description
{
    public const int MAX_LENGTH = 1000;

    /** Something other than spaces, and no NUL, which PostgreSQL cannot store. */
    public const string PATTERN = '^[^\x00]*[^\s\x00][^\x00]*$';

    public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/Du', $value) !== 1 || mb_strlen($value, 'UTF-8') > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('A description says something, in at most %d characters.', self::MAX_LENGTH));
        }
    }
}
