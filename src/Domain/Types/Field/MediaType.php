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

    /** Recognised without a doubt, and what else each can rightly be called. */
    private const array IMAGES = ['image/png' => ['image/apng'], 'image/jpeg' => [], 'image/gif' => [], 'image/webp' => []];

    /** Any text with a tag in it can look like these. */
    private const array MARKUP = ['text/html', 'image/svg+xml'];

    private const string NEVER_MARKUP = '~^((audio|font|video)/|application/pdf$|image/(?!svg\+xml$))~';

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
        if (\in_array($found->value, self::MARKUP, true)) {
            return preg_match(self::NEVER_MARKUP, $this->value) === 1;
        }

        return isset(self::IMAGES[$found->value]) && !\in_array($this->value, [$found->value, ...self::IMAGES[$found->value]], true);
    }
}
