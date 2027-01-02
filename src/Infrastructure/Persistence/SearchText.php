<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

/** Case is folded here, because each database folds a different set of letters. */
final readonly class SearchText
{
    public static function of(string $name, string $description): string
    {
        return self::fold($name . "\n" . $description);
    }

    /** For LIKE … ESCAPE '!': a backslash is read differently by each database. */
    public static function pattern(string $word): string
    {
        return self::within(self::fold($word));
    }

    /** As pattern(), for a text that is folded already. */
    public static function within(string $folded): string
    {
        return '%' . strtr($folded, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private static function fold(string $text): string
    {
        return mb_convert_case($text, \MB_CASE_FOLD, 'UTF-8');
    }
}
