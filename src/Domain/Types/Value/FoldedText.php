<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

/** A text without case and accents. A part of a text is looked for in what both are folded to. */
final readonly class FoldedText
{
    /** Those of Latin, Greek and Cyrillic letters. In other scripts, such a mark makes another letter. */
    private const string ACCENTS = '/[\x{300}-\x{36F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}]/u';

    /** Letters that are not made of another one and an accent. */
    private const array LETTERS = [
        'æ' => 'ae', 'đ' => 'd', 'ð' => 'd', 'ħ' => 'h', 'ı' => 'i', 'ł' => 'l',
        'ŋ' => 'n', 'ø' => 'o', 'œ' => 'oe', 'ŧ' => 't', 'þ' => 'th',
    ];

    public string $value;

    /** Another result than before makes what is stored stale. What to do then is in docs/architecture.md. */
    public function __construct(TextValue $text)
    {
        /** @var string $apart */
        $apart = \Normalizer::normalize((string) $text->value, \Normalizer::FORM_D);
        $folded = mb_convert_case((string) preg_replace(self::ACCENTS, '', $apart), \MB_CASE_FOLD, 'UTF-8');
        /** @var string $together */
        $together = \Normalizer::normalize(strtr($folded, self::LETTERS), \Normalizer::FORM_C);
        $this->value = $together;
    }
}
