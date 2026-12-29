<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class TextMinLength
{
    public function __construct(
        #[Constraints(minimum: 0, maximum: TextMaxLength::MAX)]
        public int $value = 0,
    ) {
        if ($value < 0 || $value > TextMaxLength::MAX) {
            throw new ValueNotValid(\sprintf('The lowest length of a text is from 0 to %d.', TextMaxLength::MAX));
        }
    }
}
