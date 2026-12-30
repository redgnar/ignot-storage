<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Value\IntegerValue;
use App\Domain\Types\Value\NamedValue;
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

    /** @param list<string> $changed */
    #[DataProvider('changes')]
    public function testItNamesTheFieldsThatGotAnotherValue(array $changed, string $now, ?string $before): void
    {
        // WHEN
        $names = self::content($now)->fieldsChangedSince($before === null ? null : self::content($before));

        // THEN
        self::assertSame($changed, array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($names, false)));
    }

    /** @return iterable<string, array{list<string>, string, string|null}> */
    public static function changes(): iterable
    {
        yield 'the first content' => [['text', 'integer'], '{"integer": 1, "text": "a", "date": null}', null];
        yield 'another value' => [['integer'], '{"integer": 2, "text": "a"}', '{"integer": 1, "text": "a"}'];
        yield 'a value where there was none, and the other way round' => [['text', 'choice'], '{"integer": 1, "text": ""}', '{"integer": 1, "choice": "a"}'];
        yield 'the same value written differently' => [[], '{"integer": 1, "decimal": 1.50}', '{"decimal": 1.5, "integer": 1}'];
        yield 'texts that are equal as numbers' => [['text'], '{"integer": 1, "text": "1e1"}', '{"integer": 1, "text": "10"}'];
    }

    #[DataProvider('documents')]
    public function testItIsWrittenAsADocumentThatReadsBackTheSame(string $written, string $document): void
    {
        // GIVEN
        $content = self::content($document);

        // WHEN
        $json = $content->toJson();

        // THEN
        self::assertSame($written, $json);
        self::assertTrue($content->equals(self::content($json)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function documents(): iterable
    {
        yield 'a field without a value' => ['{"integer":1}', '{"integer": 1, "text": null}'];
        yield 'every kind, in the order of the fields' => [
            '{"text":"a/ż\"","integer":-1,"decimal":1.5,"date":"2026-12-31","datetime":"2026-12-30T23:00:00Z","boolean":false,"choice":"a","external_address":"https://example.com/ą"}',
            '{"external_address": "https://example.com/ą", "choice": "a", "boolean": false, "datetime": "2026-12-31T00:00:00+01:00", "date": "2026-12-31", "decimal": 1.50, "integer": -1, "text": "a/ż\""}',
        ];
    }

    public function testContentWithoutValuesIsAnEmptyObject(): void
    {
        self::assertSame('{}', new ObjectContent(new Fields(...array_filter(iterator_to_array(self::fields()), static fn(Field $field): bool => !$field->required)))->toJson());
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
