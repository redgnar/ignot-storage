<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class MaskedFieldTest extends DefinitionTestCase
{
    /** @param array<string, mixed> $kind */
    #[DataProvider('values')]
    public function testNoMoreThanThePartIsLeft(array $kind, mixed $value, ?string $shown): void
    {
        self::assertSame($shown, self::masked($kind)->mask($value)->toJson());
    }

    /** @return iterable<string, array{array<string, mixed>, mixed, string|null}> */
    public static function values(): iterable
    {
        $text = ['kind' => 'text'];
        yield 'a text' => [$text, 'PL61 1090 1014 0000 0712 1981 2874', '…2874'];
        yield 'the shortest with a part' => [$text, '12345678', '…5678'];
        yield 'a shorter one' => [$text, '1234567', null];
        yield 'one of no character' => [$text, '', null];
        yield 'characters of several bytes' => [$text, 'Zażółć gęślą', '…ęślą'];
        yield 'as many bytes, and fewer characters' => [$text, 'żółwżół', null];
        yield 'characters beyond the first plane' => [$text, '1234567😀', '…567😀'];
        yield 'no text at all' => [$text, 12345678, null];
        yield 'a line in the part' => [$text, "12345\n78", "…5\n78"];
        yield 'a line at its end' => [$text, "1234567\n", "…567\n"];
        yield 'an accent of its own' => [$text, "1234567e\u{301}", "…67e\u{301}"];
        yield 'a date' => [['kind' => 'date'], '1980-02-29', '1980'];
        yield 'a moment' => [['kind' => 'datetime'], '1980-02-29T10:00:00Z', null];
        yield 'an address' => [['kind' => 'external_address'], 'https://example.org/12345678', null];
        yield 'a choice' => [['kind' => 'choice', 'options' => ['confidential']], 'confidential', null];
        yield 'a number' => [['kind' => 'integer'], 12345678, null];
        yield 'a decimal' => [['kind' => 'decimal', 'precision' => 10, 'scale' => 2], '12345678.90', null];
        yield 'a boolean' => [['kind' => 'boolean'], true, null];
        yield 'a reference' => [['kind' => 'reference', 'to' => 'unit'], '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', null];
        yield 'a file' => [['kind' => 'file'], '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', null];
    }

    /** @param array<string, mixed> $kind */
    #[TestWith([['kind' => 'text'], '12345'])]
    #[TestWith([['kind' => 'text'], '123'])]
    #[TestWith([['kind' => 'text'], "1234\n"])]
    #[TestWith([['kind' => 'date'], '198'])]
    #[TestWith([['kind' => 'date'], '29.0'])]
    #[TestWith([['kind' => 'date'], '19800'])]
    #[TestWith([['kind' => 'date'], ''])]
    #[TestWith([['kind' => 'integer'], '1'])]
    public function testAPartThatIsNoneIsRefused(array $kind, string $part): void
    {
        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        self::masked($kind)->read($part);
    }

    public function testAMaskIsOnlyRead(): void
    {
        // GIVEN
        $field = self::masked(['kind' => 'text', 'required' => true]);

        // THEN
        self::assertSame(['status', 'public', 'A field.', true], [$field->name->value, $field->classification->value, $field->description->value, $field->required]);
        self::assertSame(MaskedPart::LastCharacters, $field->shows());
        self::assertSame('…1234', $field->read('1234')->toJson());
        self::assertNull($field->read('')->toJson());
        self::assertFalse($field->read('')->equals($field->read('')));
    }

    public function testAMaskCanLeaveNothingOfAnyKind(): void
    {
        foreach ([['kind' => 'text'], ['kind' => 'date']] as $kind) {
            // GIVEN
            $field = new MaskedField(self::masked($kind)->field, MaskedPart::Nothing);

            // THEN
            self::assertSame([MaskedPart::Nothing, null], [$field->shows(), $field->mask('1980-02-29')->toJson()]);
        }
    }

    /** @param array<string, mixed> $kind */
    private static function masked(array $kind): MaskedField
    {
        return new MaskedField(self::firstOf(self::parse([self::field($kind)])->fields));
    }
}
