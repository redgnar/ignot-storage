<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

final class ChoiceField extends Field
{
    public private(set) Options $options;

    public function characters(): int
    {
        return Option::MAX_LENGTH;
    }
}
