<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\TypeName;

/** What a profile sees of one type. A classification without a rule is hidden. */
final readonly class TypeRule
{
    /** @param FieldRules $fields those that differ from their classification */
    public function __construct(
        public TypeName $type,
        public ?RowFilter $filter,
        public ClassificationRules $classifications,
        public FieldRules $fields,
    ) {}
}
