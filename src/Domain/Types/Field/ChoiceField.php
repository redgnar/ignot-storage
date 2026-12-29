<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

final class ChoiceField extends Field
{
    public private(set) ChoiceOptions $options;

    public function characters(): int
    {
        return ChoiceOption::MAX_LENGTH;
    }
}
