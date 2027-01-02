<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;

/** What an issuer writes into its tokens, compared letter for letter. */
abstract readonly class TokenWord
{
    public const int MAX_LENGTH = 200;
    private const string PATTERN = '^[!-~]+$';

    final public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('It has 1 to %d printable ASCII characters, and no space.', self::MAX_LENGTH));
        }
    }
}
