<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\NamedValue;
use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Value\IntegerValue;
use PHPUnit\Framework\Attributes\DataProvider;

final class ObjectContentTest extends ObjectsTestCase
{
    #[DataProvider('pairs')]
    public function testTheSameContentCanBeWrittenInManyWays(bool $same, string $one, string $other): void
    {
        self::assertSame($same, self::content($one)->equals(self::content($other)));
        self::assertSame($same, self::content($other)->equals(self::content($one)));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function pairs(): iterable
    {
        yield 'the order of members' => [true, '{"integer": 1, "text": "a"}', '{"text": "a", "integer": 1}'];
        yield 'zeros of a decimal' => [true, '{"integer": 1, "decimal": 1.50}', '{"integer": 1, "decimal": 15e-1}'];
        yield 'two offsets of one moment' => [true, '{"integer": 1, "datetime": "2026-12-31T00:00:00+01:00"}', '{"integer": 1, "datetime": "2026-12-30T23:00:00Z"}'];
        yield 'no value' => [true, '{"integer": 1, "text": null}', '{"integer": 1}'];

        yield 'another value' => [false, '{"integer": 1}', '{"integer": 2}'];
        yield 'a value and none' => [false, '{"integer": 1, "text": ""}', '{"integer": 1}'];
        yield 'values of different fields' => [false, '{"integer": 1, "text": "a"}', '{"integer": 1, "choice": "a"}'];
        yield 'texts that are equal as numbers' => [false, '{"integer": 1, "text": "1e1"}', '{"integer": 1, "text": "10"}'];
    }

    public function testARequiredFieldNeedsAValue(): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage('"integer" has to have a value');

        // WHEN
        new ObjectContent(self::fields());
    }

    public function testAValueNeedsAField(): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage('a field of its own');

        // WHEN
        new ObjectContent(self::fields(), new NamedValue(new FieldName('integer'), new IntegerValue(1)), new NamedValue(new FieldName('other'), new IntegerValue(1)));
    }

    public function testAFieldHasOneValue(): void
    {
        // GIVEN
        $value = new NamedValue(new FieldName('integer'), new IntegerValue(1));

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new ObjectContent(self::fields(), $value, $value);
    }
}
