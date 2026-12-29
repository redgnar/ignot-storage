<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use Ingot\Attribute\Name as Key;

final class TextField extends Field
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        bool $required = false,
        bool $filterable = false,
        #[Key('max_length')]
        public readonly TextMaxLength $maxLength = new TextMaxLength(),
    ) {
        parent::__construct($name, $classification, $description, $required, $filterable);
    }

    public function characters(): int
    {
        return $this->maxLength->value;
    }
}
