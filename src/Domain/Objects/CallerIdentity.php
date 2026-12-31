<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** Who asked, in the words of whoever called: the store does not check it. */
#[Transparent]
final readonly class CallerIdentity
{
    public const int MAX_LENGTH = 200;

    private const string PATTERN = '^[!-~]([ -~]*[!-~])?$';

    public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('The identity of a caller has 1 to %d printable ASCII characters.', self::MAX_LENGTH));
        }
    }
}
