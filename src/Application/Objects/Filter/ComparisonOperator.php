<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

enum ComparisonOperator: string
{
    case Equal = '==';
    case NotEqual = '!=';
    case Below = '<';
    case AtMost = '<=';
    case Above = '>';
    case AtLeast = '>=';

    public function opposite(): self
    {
        return match ($this) {
            self::Equal => self::NotEqual,
            self::NotEqual => self::Equal,
            self::Below => self::AtLeast,
            self::AtMost => self::Above,
            self::Above => self::AtMost,
            self::AtLeast => self::Below,
        };
    }
}
