<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class TextMaxLength
{
    public const int MAX = 1_000_000;

    /** An index entry has a size limit on every database, and a character takes up to four bytes. */
    public const int MAX_FILTERABLE = 255;

    /** As long as one that can be filtered by: a longer one is not a name but a document. */
    public const int MAX_SEARCHABLE = 255;

    public function __construct(
        #[Constraints(minimum: 1, maximum: self::MAX)]
        public int $value = self::MAX,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw new ValueNotValid(\sprintf('The length of a text is from 1 to %d.', self::MAX));
        }
    }
}
