<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Shape;

use App\Application\Objects\Filter\ComparisonOperator;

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

    public static function of(ComparisonOperator $operator): self
    {
        return self::from($operator->value);
    }
}
