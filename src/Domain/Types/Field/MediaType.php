<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class MediaType
{
    public const int MAX_LENGTH = 127;

    public const string PATTERN = '^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$';

    /** Content that is recognised without a doubt, and has one name only. */
    private const array UNMISTAKABLE = ['text/html', 'image/svg+xml', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    public function __construct(
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $value,
    ) {
        if (preg_match('~' . self::PATTERN . '~D', $value) !== 1 || \strlen($value) > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('A media type is written like "application/pdf", in lowercase, and has at most %d characters.', self::MAX_LENGTH));
        }
    }

    /** @param self $found what the content looks like */
    public function isContradictedBy(self $found): bool
    {
        return $found->value !== $this->value && \in_array($found->value, self::UNMISTAKABLE, true);
    }
}
