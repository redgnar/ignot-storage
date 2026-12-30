<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;

final readonly class TextValue extends SimpleValue
{
    public function __construct(string $text, TextMinLength $minLength, TextMaxLength $maxLength)
    {
        $length = mb_strlen($text, 'UTF-8');

        if ($length < $minLength->value) {
            throw new ValueNotValid(\sprintf('The text has fewer than %d characters.', $minLength->value));
        }

        if ($length > $maxLength->value) {
            throw new ValueNotValid(\sprintf('The text has more than %d characters.', $maxLength->value));
        }

        // PostgreSQL cannot store it.
        if (str_contains($text, "\0")) {
            throw new ValueNotValid('The text contains a NUL character.');
        }

        parent::__construct($text);
    }
}
