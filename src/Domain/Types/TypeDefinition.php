<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Field\Fields;

final readonly class TypeDefinition
{
    public function __construct(
        public TypeName $name,
        public Description $description,
        public Fields $fields,
    ) {}

    public function equals(self $other): bool
    {
        // The == operator would find the options "1" and "01" equal, and serialize() tells a
        // value used twice from two equal ones.
        return var_export($this, true) === var_export($other, true);
    }
}
