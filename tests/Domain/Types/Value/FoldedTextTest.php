<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Value;

use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\TextValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FoldedTextTest extends TestCase
{
    /** Stored texts were folded like this. When one of these has to change, see docs/architecture.md, "When the folding changes". */
    #[DataProvider('texts')]
    public function testNeitherCaseNorAccentsAreLeft(string $text, string $folded): void
    {
        self::assertSame($folded, self::fold($text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'nothing' => ['', ''];
        yield 'ASCII' => ['Unit 7, "A_%!\\"', 'unit 7, "a_%!\\"'];
        yield 'Polish' => ['ŻÓŁĆ zażółć gęślą jaźń', 'zolc zazolc gesla jazn'];
        yield 'letters that are not made of others' => ['ÆæĐđÐðĦħŁłŊŋØøŒœŦŧÞþ', 'aeaeddddhhllnnoooeoettthth'];
        yield 'German' => ['Straße STRASSE ẞ Ümlaut', 'strasse strasse ss umlaut'];
        yield 'Turkish, every i is one' => ['IıİiI', 'iiiii'];
        yield 'composed' => ["\u{E9}\u{1EDF}", 'eo'];
        yield 'decomposed' => ["e\u{301}o\u{31B}\u{309}", 'eo'];
        yield 'an accent that stands alone' => ["\u{301}", ''];
        yield 'marks of every block' => ["a\u{300}\u{36F}\u{1AB0}\u{1AFF}\u{1DC0}\u{1DFF}\u{20D0}\u{20FF}\u{FE20}\u{FE2F}b", 'ab'];
        yield 'letters that become longer' => ["\u{FB03}\u{149}", "ffi\u{2BC}n"];
        yield 'Greek' => ["ΆΣ ᾼ ς ΐ", 'ασ α σ ι'];
        yield 'Cyrillic' => ['Ёлка Й Україна', 'елка и украіна'];
        yield 'marks that make another letter elsewhere' => ["\u{304C} \u{915}\u{941} \u{D55C}\u{AD6D}", "\u{304C} \u{915}\u{941} \u{D55C}\u{AD6D}"];
        yield 'Hangul in its parts' => ["\u{1112}\u{1161}\u{11AB}", "\u{D55C}"];
    }

    public function testFoldingAgainChangesNothingAndNoCharacterBecomesMoreThanThree(): void
    {
        $changed = $long = [];

        foreach ([[1, 0xD7FF], [0xE000, 0x1FFFF]] as [$first, $last]) {
            for ($code = $first; $code <= $last; ++$code) {
                $folded = self::fold(mb_chr($code));

                if (self::fold($folded) !== $folded) {
                    $changed[] = dechex($code);
                }

                if (mb_strlen($folded) > 3) {
                    $long[] = dechex($code);
                }
            }
        }

        self::assertSame([[], []], [$changed, $long]);
    }

    private static function fold(string $text): string
    {
        return new FoldedText(new TextValue($text, new TextMinLength(), new TextMaxLength()))->value;
    }
}
