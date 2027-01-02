<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Application\Objects\Filter\ComparisonOperator;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\TextField;

enum ComparisonKind: string
{
    case Equal = '==';
    case NotEqual = '!=';
    case Below = '<';
    case AtMost = '<=';
    case Above = '>';
    case AtLeast = '>=';
    case Among = 'in';
    case Present = 'present';
    case Absent = 'absent';
    case Contains = 'contains';
    case ContainsNot = 'not contains';

    /** Whether objects with values next to each other meet it. */
    public function isRange(): bool
    {
        return \in_array($this, [self::Below, self::AtMost, self::Above, self::AtLeast, self::Present], true);
    }

    /** Whether it reads the texts themselves, for which there is no index. */
    public function isSearch(): bool
    {
        return $this === self::Contains || $this === self::ContainsNot;
    }

    /** What a field needs for it, so that the store does not refuse it. */
    public function isAllowedFor(SimpleField $field): bool
    {
        return match ($this) {
            self::Contains, self::ContainsNot => $field instanceof TextField && $field->searchable,
            default => $field->filterable,
        };
    }

    public static function of(ComparisonOperator $operator): self
    {
        return self::from($operator->value);
    }
}
