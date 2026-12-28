<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use Ingot\Attribute\Constraints;

final class ChoiceField extends Field
{
    public const int MAX_OPTIONS = 200;

    public const int MAX_OPTION_LENGTH = 64;

    /** @var non-empty-list<string> */
    #[Constraints(minItems: 1, maxItems: self::MAX_OPTIONS, uniqueItems: true)]
    public private(set) array $options;
}
