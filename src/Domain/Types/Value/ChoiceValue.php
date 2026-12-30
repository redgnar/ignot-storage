<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\ChoiceOptions;

final readonly class ChoiceValue extends SimpleValue
{
    public function __construct(ChoiceOption $chosen, ChoiceOptions $options)
    {
        if (!$options->contain($chosen)) {
            throw new ValueNotValid('The value is not one of the options.');
        }

        parent::__construct($chosen->value);
    }
}
