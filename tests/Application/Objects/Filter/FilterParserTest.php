<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Filter;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\AnyFilter;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Filter\FieldPresence;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\Filter\IdFilter;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Filter\ParameterUse;
use App\Application\Objects\Filter\TextSearch;
use App\Application\Objects\QueryFinding;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class FilterParserTest extends DefinitionTestCase
{
    #[DataProvider('filters')]
    public function testAnExpressionBecomesAFilter(string $expression, string $filter): void
    {
        self::assertSame($filter, self::written(FilterParser::parse($expression, self::fields())));
    }

    /** @return iterable<array{string, string}> */
    public static function filters(): iterable
    {
        yield ['total == 1', 'total == 1'];
        yield ['total >= -1', 'total >= -1'];
        yield ['total < +1', 'total < 1'];
        yield ['price <= 1', 'price <= 1.00'];
        yield ['price > -1.5', 'price > -1.50'];
        yield ['status == "a\'b"', "status == a'b"];
        yield ["status == 'żółć'", 'status == żółć'];
        yield ['status == "\\\\u\\/\\n"', "status == \\u/\n"];
        yield ['status == "\\"\\\'\\t\\r"', "status == \"'\t\r"];
        yield ["address.city == 'a'", 'address.city == a'];
        yield ["address.city != 'a'", '(address.city != a or address.city is empty)'];
        yield ["office.city != 'a'", 'office.city != a'];
        yield ['office.floor != 1', '(office.floor != 1 or office.floor is empty)'];
        yield ['not address.lift and address.city != null', '((address.lift != true or address.lift is empty) and address.city is given)'];
        yield ['address.floor in [1, 2] and total == 1', '((address.floor == 1 or address.floor == 2) and total == 1)'];
        yield ["at == '2026-12-31T00:00:00+01:00'", 'at == 2026-12-30T23:00:00Z'];

        // An opposite is about the whole list, not about one of its entries.
        yield ["items.city == 'a'", 'some items(items.city == a)'];
        yield ["items.city != 'a'", 'no items(items.city == a)'];
        yield ["not (items.city != 'a')", 'some items(items.city == a)'];
        yield ['items.floor < 1', 'some items(items.floor < 1)'];
        yield ['not (items.floor < 1)', 'no items(items.floor < 1)'];
        yield ['items.floor in [1, 2]', 'some items((items.floor == 1 or items.floor == 2))'];
        yield ['items.floor not in [1, 2]', 'no items((items.floor == 1 or items.floor == 2))'];
        yield ['not (items.floor not in [1])', 'some items((items.floor == 1))'];
        yield ['items.floor == null', 'no items(items.floor is given)'];
        yield ['items.floor != null', 'some items(items.floor is given)'];
        yield ['not (items.floor == null)', 'some items(items.floor is given)'];
        yield ['items.lift and not items.lift', '(some items(items.lift == true) and no items(items.lift == true))'];
        yield ["tags == 'a' and tags != null", '(some tags(tags == a) and some tags(tags is given))'];

        // An object without a value has another value than every one there is.
        yield ['total != 1', '(total != 1 or total is empty)'];
        yield ['must != 1', 'must != 1'];
        yield ['total == null', 'total is empty'];
        yield ['total != null', 'total is given'];
        yield ['total in [1]', '(total == 1)'];
        yield ['total in [1, -2,]', '(total == 1 or total == -2)'];
        yield ['total not in [1, 2]', '((total != 1 and total != 2) or total is empty)'];
        yield ['must not in [1, 2]', '(must != 1 and must != 2)'];

        yield ['paid', 'paid == true'];
        yield ['!paid', '(paid != true or paid is empty)'];
        yield ['paid == false', 'paid == false'];

        yield ['must == 1 or must == 2 and must == 3', '(must == 1 or (must == 2 and must == 3))'];
        yield ['(must == 1 || must == 2) && must == 3', '((must == 1 or must == 2) and must == 3)'];

        yield ['not (total == 1)', '(total != 1 or total is empty)'];
        yield ['not (total != 1)', 'total == 1'];
        yield ['not (total < 1)', '(total >= 1 or total is empty)'];
        yield ['not (must <= 1)', 'must > 1'];
        yield ['not (must > 1)', 'must <= 1'];
        yield ['not (must >= 1)', 'must < 1'];
        yield ['not (total == null)', 'total is given'];
        yield ['not (total != null)', 'total is empty'];
        yield ['not (total in [1, 2])', '((total != 1 and total != 2) or total is empty)'];
        yield ['not (total not in [1, 2])', '(total == 1 or total == 2)'];
        yield ['not (must == 1 and must == 2)', '(must != 1 or must != 2)'];
        yield ['not (must == 1 or not (must == 2))', '(must != 1 and must == 2)'];
        yield ['not not paid', 'paid == true'];
        yield ["title contains 'Żółw_%'", 'title has zolw_%'];
        yield ["not (title contains 'a')", 'title has not a'];
        yield ["not (not (title contains 'a'))", 'title has a'];
        yield ["title contains 'a' and not (address.street contains 'b' or paid)", '(title has a and (address.street has not b and (paid != true or paid is empty)))'];
        yield ["names contains 'a'", 'some names(names has a)'];
        yield ["not (names contains 'a')", 'no names(names has a)'];
        yield ["items.street contains 'a'", 'some items(items.street has a)'];
        yield ["id == '0195C1A2-7B3E-7F10-9C44-00000000000A'", 'id among 0195c1a2-7b3e-7f10-9c44-00000000000a'];
        yield ["id != '0195c1a2-7b3e-7f10-9c44-00000000000a'", 'id not among 0195c1a2-7b3e-7f10-9c44-00000000000a'];
        yield ["not (id == '0195c1a2-7b3e-7f10-9c44-00000000000a')", 'id not among 0195c1a2-7b3e-7f10-9c44-00000000000a'];
        yield ["not (id != '0195c1a2-7b3e-7f10-9c44-00000000000a')", 'id among 0195c1a2-7b3e-7f10-9c44-00000000000a'];
        yield ["id in ['0195c1a2-7b3e-7f10-9c44-00000000000b', '0195c1a2-7b3e-7f10-9c44-00000000000a', '0195c1a2-7b3e-7f10-9c44-00000000000a']", 'id among 0195c1a2-7b3e-7f10-9c44-00000000000a 0195c1a2-7b3e-7f10-9c44-00000000000b'];
        yield ["id not in ['0195c1a2-7b3e-7f10-9c44-00000000000a']", 'id not among 0195c1a2-7b3e-7f10-9c44-00000000000a'];
        yield ["not (id not in ['0195c1a2-7b3e-7f10-9c44-00000000000a']) and paid", '(id among 0195c1a2-7b3e-7f10-9c44-00000000000a and paid == true)'];
        // It may be longer than the field allows, and is longer folded.
        yield [\sprintf("title contains '%s'", str_repeat('ß', 255)), 'title has ' . str_repeat('ss', 255)];
    }

    /** @param list<string> $codes */
    #[DataProvider('refused')]
    public function testWhatIsNoFilterIsRefused(string $expression, array $codes, string $message): void
    {
        try {
            // WHEN
            FilterParser::parse($expression, self::fields());
            self::fail('The filter was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame($codes, array_map(static fn(QueryFinding $finding): string => $finding->code, $refusal->findings));
            self::assertSame('filter', $refusal->findings[0]->parameter);
            self::assertStringContainsString($message, $refusal->findings[0]->message);
        }
    }

    #[TestWith(['hide'])]
    #[TestWith(['mask'])]
    public function testAFieldThatIsNotShownIsRefusedInTheWordsForOneThatIsNot(string $visibility): void
    {
        // GIVEN
        $hidden = ['total', 'address.city', 'tags', 'items'];
        $rule = json_encode(['classifications' => ['public' => 'show'], 'fields' => array_fill_keys($hidden, $visibility)], \JSON_THROW_ON_ERROR);
        $shown = new AccessDocuments()->profile(\sprintf('{"description": "A.", "types": {"order": %s}}', $rule))->named(new ProfileName('reader'))->types->of(new TypeName('order'))?->shown(self::fields());
        self::assertNotNull($shown);

        foreach (['total == 1', 'total == "a"', 'total', 'address.city == null', "tags in ['a']", 'items == null', 'items.city == 1'] as $filter) {
            $words = [];

            foreach ([$filter, (string) preg_replace('/city|^[a-z]+(?!\.)/', 'nothing', $filter, 1)] as $expression) {
                try {
                    // WHEN
                    FilterParser::parse($expression, $shown);
                    self::fail('The filter was accepted.');
                } catch (QueryNotValid $refusal) {
                    $words[] = array_map(static fn(QueryFinding $finding): array => [$finding->parameter, $finding->code, (string) preg_replace('/"[a-z.]+"/', '"…"', $finding->message)], $refusal->findings);
                }
            }

            // THEN
            self::assertSame('query.unknown_field', $words[0][0][1] ?? null, $filter);
            self::assertSame($words[1], $words[0], $filter);
        }

        self::assertSame($visibility === 'mask', array_any(iterator_to_array($shown), static fn(Field $field): bool => $field->name->value === 'total'));
    }

    public function testNoFieldThatCannotBeUsedIsSuggested(): void
    {
        foreach (['{"address.city": "mask"}' => '"address" is a structure. Name one of its fields, such as "address.floor".', '{"address": "show", "address.city": "mask", "address.floor": "mask", "address.lift": "mask", "address.note": "mask", "address.street": "mask"}' => 'none of its fields can be named here'] as $rules => $message) {
            // GIVEN
            $shown = new AccessDocuments()->profile(\sprintf('{"description": "A.", "types": {"order": {"classifications": {"public": "show"}, "fields": %s}}}', $rules))->named(new ProfileName('reader'))->types->of(new TypeName('order'))?->shown(self::fields());
            self::assertNotNull($shown);

            try {
                // WHEN
                FilterParser::parse('address == null', $shown);
                self::fail('The filter was accepted.');
            } catch (QueryNotValid $refusal) {
                // THEN
                self::assertStringContainsString($message, $refusal->findings[0]->message);
            }
        }
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function refused(): iterable
    {
        yield 'nothing' => [' ', ['query.not_valid'], 'Unexpected token "end of expression"'];
        yield 'half an expression' => ['total ==', ['query.not_valid'], 'position'];
        yield 'two expressions' => ['paid paid', ['query.not_valid'], 'Unexpected token'];
        yield 'too deep a nesting' => [str_repeat('(', 500) . 'paid' . str_repeat(')', 500), ['query.not_valid'], ''];

        yield 'an unknown field' => ['other == 1', ['query.unknown_field'], '"other"'];
        yield 'an id that is none' => ['id == 1', ['query.not_valid'], '"id" cannot have this value. The id of an object is a UUID of version 7.'];
        yield 'ids that are none' => ["id in ['a', '0195c1a2-7b3e-7f10-9c44-00000000000a', null, total]", ['query.not_valid', 'query.not_valid', 'query.not_valid'], '"id"'];
        yield 'no id' => ['id == null', ['query.not_valid'], '"id"'];
        yield 'an order of ids' => ["id > '0195c1a2-7b3e-7f10-9c44-00000000000a'", ['query.not_allowed'], 'only'];
        yield 'an id on its own' => ['id', ['query.not_allowed'], 'only'];
        yield 'a part of an id' => ["id contains 'a'", ['query.not_allowed'], 'only'];
        yield 'an id among nothing' => ['id in []', ['query.not_allowed'], 'at least one value'];
        yield 'an id that is given, outside a profile' => ['id == given.a', ['query.not_valid'], '"id"'];
        yield 'an id of an entry' => ['items.id == 1', ['query.unknown_field'], '"items.id"'];
        yield 'a field without an index' => ['note == null', ['query.not_filterable'], '"note"'];
        yield 'a field of a field' => ['total.a == 1', ['query.unknown_field'], '"total.a"'];
        yield 'a field that is not in the structure' => ['address.total == 1', ['query.unknown_field'], '"address.total"'];
        yield 'a field of a structure without an index' => ['address.note == null', ['query.not_filterable'], '"address.note"'];
        yield 'a structure' => ['address == null', ['query.not_filterable'], 'such as "address.city"'];
        yield 'a list of structures' => ['items == null', ['query.not_filterable'], '"items" is a list. Name one of its fields, such as "items.city"'];
        yield 'a field of a list without an index' => ['items.note == null', ['query.not_filterable'], '"items.note"'];
        yield 'a list without an index' => ['words == null', ['query.not_filterable'], '"words"'];
        yield 'what the store calls an entry' => ["tags.value == 'a'", ['query.unknown_field'], '"tags.value"'];
        yield 'a list that is no boolean' => ['tags', ['query.not_allowed'], '"tags" is not a boolean'];
        yield 'a value an entry cannot have' => ["tags == 'abcdef'", ['query.not_valid'], '"tags" cannot have this value'];
        yield 'a structure on its own' => ['address', ['query.not_filterable'], '"address" is a structure'];
        yield 'a field of a structure that is no boolean' => ['address.city', ['query.not_allowed'], '"address.city" is not a boolean'];
        yield 'too deep a field' => ['address.city.a == 1', ['query.not_allowed'], 'name of a field on its left'];
        yield 'a field that is called' => ['address.city() == 1', ['query.not_allowed'], 'name of a field on its left'];
        yield 'a field in brackets' => ['address["city"] == 1', ['query.not_allowed'], 'name of a field on its left'];
        yield 'a field that may be missing' => ['address?.city == 1', ['query.not_allowed'], 'name of a field on its left'];
        yield 'everything that is wrong' => ['other == 1 and (note == "a" or total == "1") and total', ['query.unknown_field', 'query.not_filterable', 'query.not_valid', 'query.not_allowed'], '"other"'];
        yield 'every wrong value of a list' => ['total in ["a", 1, "b"]', ['query.not_valid', 'query.not_valid'], '"total"'];

        yield 'a value of another type' => ['total == 1.5', ['query.not_valid'], '"total" cannot have this value'];
        yield 'a value beyond the limits of the field' => ['must == 100', ['query.not_valid'], 'above the highest one allowed, which is 99'];
        yield 'an infinite number' => ['price < 1e999', ['query.not_valid'], '"price"'];
        yield 'a text that is not UTF-8' => ["status == '\xff'", ['query.not_valid'], 'not UTF-8'];
        yield 'a text with a character that cannot be stored' => ["status == \"\0\"", ['query.not_valid'], 'NUL'];

        foreach (['\u017c', '\\\\\u017c', '\xff', '\0', '\d', '\101'] as $text) {
            yield 'a text with ' . $text => [\sprintf('status == "%s"', $text), ['query.not_valid'], 'written as it is'];
        }


        yield 'a part of a field that is not searchable' => ["status contains 'a'", ['query.not_searchable'], '"status" is not searchable'];
        yield 'a part of a number' => ["total contains 'a'", ['query.not_searchable'], '"total" is not searchable'];
        yield 'a part of a structure' => ["address contains 'a'", ['query.not_searchable'], '"address" is a structure'];
        yield 'a part of an unknown field' => ["other contains 'a'", ['query.unknown_field'], '"other"'];
        yield 'a searchable field that is compared' => ["title == 'a'", ['query.not_filterable'], '"title" is not filterable'];
        yield 'a part that is nothing' => ["title contains ''", ['query.not_valid'], 'at least one character'];
        yield 'a part that is an accent alone' => ["title contains '\u{301}'", ['query.not_valid'], 'at least one character'];
        yield 'a part that is too long' => [\sprintf("title contains '%s'", str_repeat('a', 256)), ['query.not_valid'], '"title" cannot contain this. The text has more than 255 characters.'];
        yield 'a part that cannot be stored' => ["title contains \"\0\"", ['query.not_valid'], 'NUL'];
        yield 'a part that is not UTF-8' => ["title contains '\xff'", ['query.not_valid'], 'not UTF-8'];

        foreach (['1', 'null', 'true', 'title', '["a"]', '-"a"', 'given.a'] as $part) {
            yield 'a part that is no text: ' . $part => ['title contains ' . $part, ['query.not_allowed'], 'a text in quotes'];
        }

        yield 'a search after a "not" without parentheses' => ["not title contains 'a'", ['query.not_allowed'], 'needs parentheses'];
        yield 'a value alone' => ['true', ['query.not_allowed'], 'made of comparisons'];
        yield 'a field that is no answer' => ['not total', ['query.not_allowed'], 'not a boolean'];
        yield 'a "not" without parentheses' => ['not total == 1', ['query.not_allowed'], 'needs parentheses'];
        yield 'a value on the left' => ['1 == total', ['query.not_allowed'], 'on its left'];
        yield 'two fields' => ['total == must', ['query.not_allowed'], 'not a value'];
        yield 'a sum' => ['total == 1 + 1', ['query.not_allowed'], 'not a value'];
        yield 'a negative text' => ['status == -"a"', ['query.not_allowed'], 'not a value'];
        yield 'an order around null' => ['total < null', ['query.not_allowed'], 'compare with null'];
        yield 'null in a list' => ['total in [null]', ['query.not_allowed'], 'not a value'];
        yield 'an empty list' => ['total in []', ['query.not_allowed'], 'at least one value'];
        yield 'a value that is given later, outside a profile' => ['total == given.total', ['query.not_allowed'], 'not a value'];
        yield 'no list' => ['total in 1', ['query.not_allowed'], 'at least one value'];
        yield 'a list with names' => ['total in {a: 1}', ['query.not_allowed'], 'at least one value'];
        yield 'a list with numbers of its own' => ['total in {"1": 2, "5": 5}', ['query.not_allowed'], 'at least one value'];
        yield 'a range' => ['total in 1..5', ['query.not_allowed'], 'at least one value'];

        foreach (['total === 1', 'status matches "/a/"', 'status starts with "a"', 'paid xor paid', 'constant("PHP_VERSION")', 'total["a"]', 'paid ? paid : paid', 'paid ?? paid', '-total', '[1]', '{a: 1}'] as $expression) {
            yield $expression => [$expression, ['query.not_allowed'], 'made of comparisons'];
        }
    }

    public function testAProfileComparesWithValuesThatAreGivenLater(): void
    {
        // WHEN
        $uses = FilterParser::parameters("total == given.a and not (address.city in ['x', given.b]) or tags != given.b and items.floor > given.a and paid or total == null or id != given.c", self::fields());

        // THEN
        self::assertSame(['a total', 'b address.city', 'b tags', 'a items.floor', 'c id'], array_map(static fn(ParameterUse $use): string => $use->parameter->value . ' ' . $use->path(), iterator_to_array($uses)));
    }

    /** @param list<string> $codes */
    #[DataProvider('refusedInProfiles')]
    public function testAGivenValueIsNothingButAValue(string $expression, array $codes): void
    {
        try {
            // WHEN
            FilterParser::parameters($expression, self::fields());
            self::fail('The filter was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame($codes, array_map(static fn(QueryFinding $finding): string => $finding->code, $refusal->findings));
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedInProfiles(): iterable
    {
        yield 'as a part of a text' => ['title contains given.a', ['query.not_allowed']];
        yield 'as a condition' => ['given.a', ['query.unknown_field']];
        yield 'on the left' => ['given.a == 1', ['query.unknown_field']];
        yield 'on both sides' => ['given.a == given.a', ['query.unknown_field']];
        yield 'as a whole list' => ['total in given.a', ['query.not_allowed']];
        yield 'with a sign' => ['total == -given.a', ['query.not_allowed']];
        yield 'without a name' => ['total == given', ['query.not_allowed']];
        yield 'with a name no parameter can have' => ['total == given.A', ['query.not_valid']];
        yield 'in brackets' => ['total == given["a"]', ['query.not_allowed']];
        yield 'that may be missing' => ['total == given?.a', ['query.not_allowed']];
        yield 'another field' => ['total == address.floor', ['query.not_allowed']];
        yield 'too many of them' => [implode(' or ', array_fill(0, 101, 'total == given.a')), ['query.not_valid']];
    }

    public function testAProfileIsFilledWithTheValuesOfAToken(): void
    {
        // GIVEN
        $values = new GivenValues(new GivenValue(new ParameterName('a'), 7), new GivenValue(new ParameterName('b'), 'x'));

        // THEN
        self::assertSame(
            '((total == 7 or address.city == x) or some tags(tags == x))',
            self::written(FilterParser::filled('total == given.a or address.city == given.b or tags == given.b', self::fields(), $values)),
        );
    }

    #[TestWith(['total == given.b'])]
    #[TestWith(['total == given.c'])]
    #[TestWith(['id == given.b'])]
    #[TestWith(['id == given.c'])]
    #[TestWith(['paid or id not in [given.a]'])]
    #[TestWith(['total == 1 or total in [2, given.c]'])]
    public function testAValueThatIsMissingOrDoesNotFitLeavesNoFilter(string $expression): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        FilterParser::filled($expression, self::fields(), new GivenValues(new GivenValue(new ParameterName('b'), 'x')));
    }

    public function testAReferenceToAnUnknownTypeNeverSaysItsName(): void
    {
        // GIVEN
        $fields = new TypeDefinitionParser()->parse('{"name": "a", "description": "A.", "fields": [{"name": "to", "kind": "reference", "to": "secret", "classification": "public", "description": "A."}]}')->fields;
        $id = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';
        $refusal = static function (string $value, TypeNames $known) use ($fields): ?string {
            try {
                FilterParser::parse(\sprintf('to == %s', $value), $fields, $known);

                return null;
            } catch (QueryNotValid $refusal) {
                return $refusal->findings[0]->message;
            }
        };

        // WHEN
        $messages = array_map(static fn(string $value): ?string => $refusal($value, new TypeNames(new TypeName('a'))), ["'/objects/secret/{$id}'", "'/objects/other/{$id}'", "'x'", '1']);

        // THEN
        self::assertSame(array_fill(0, 4, 'The field "to" cannot have this value. The id of an object is a UUID of version 7.'), $messages);
        self::assertNull($refusal("'{$id}'", new TypeNames(new TypeName('a'))));
        self::assertNull($refusal("'/objects/secret/{$id}'", new TypeNames(new TypeName('secret'))));
        self::assertStringContainsString('"secret"', (string) $refusal("'x'", new TypeNames(new TypeName('secret'))));
    }

    public function testTheLimitsAreAllowed(): void
    {
        // GIVEN
        $values = static fn(int $count): string => 'must in [' . implode(',', array_fill(0, $count, '1')) . ']';
        $ids = static fn(int $count): string => 'id in [' . implode(',', array_fill(0, $count, "'0195c1a2-7b3e-7f10-9c44-00000000000a'")) . ']';
        $long = static fn(int $length): string => str_pad('must == 1', $length);

        // THEN
        self::assertInstanceOf(AnyFilter::class, FilterParser::parse($values(FilterParser::MAX_COMPARISONS), self::fields()));
        self::assertInstanceOf(IdFilter::class, FilterParser::parse($ids(100), self::fields()));
        $this->testWhatIsNoFilterIsRefused($ids(101), ['query.not_valid'], 'at most');
        $this->testWhatIsNoFilterIsRefused($ids(100) . ' or paid', ['query.not_valid'], 'at most 100 comparisons');
        self::assertInstanceOf(FieldComparison::class, FilterParser::parse($long(FilterParser::MAX_LENGTH), self::fields()));
        $this->testWhatIsNoFilterIsRefused($values(FilterParser::MAX_COMPARISONS + 1), ['query.not_valid'], 'at most 100 comparisons');
        $this->testWhatIsNoFilterIsRefused($values(99) . ' or total == null or paid', ['query.not_valid'], 'at most 100 comparisons');
        $this->testWhatIsNoFilterIsRefused($long(FilterParser::MAX_LENGTH + 1), ['query.not_valid'], 'at most 4000 characters');
    }

    private static function written(ObjectFilter $filter): string
    {
        return match (true) {
            $filter instanceof EveryFilter => '(' . implode(' and ', array_map(self::written(...), $filter->filters)) . ')',
            $filter instanceof AnyFilter => '(' . implode(' or ', array_map(self::written(...), $filter->filters)) . ')',
            $filter instanceof EntryFilter => \sprintf('%s %s(%s)', $filter->some ? 'some' : 'no', $filter->list->name->value, self::written($filter->condition)),
            $filter instanceof FieldPresence => $filter->field->path() . ($filter->present ? ' is given' : ' is empty'),
            $filter instanceof FieldComparison => $filter->field->path() . ' ' . $filter->operator->value . ' ' . (\is_bool($filter->value->value) ? json_encode($filter->value->value) : $filter->value->value),
            $filter instanceof IdFilter => 'id ' . ($filter->among ? 'among ' : 'not among ') . implode(' ', array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($filter->ids, false))),
            $filter instanceof TextSearch => $filter->field->path() . ($filter->contains ? ' has ' : ' has not ') . $filter->part->value,
            default => self::fail('A filter of another kind.'),
        };
    }

    private static function fields(): Fields
    {
        $inner = [
            self::field(['name' => 'city', 'max_length' => 9, 'required' => true, 'filterable' => true]),
            self::field(['name' => 'floor', 'kind' => 'integer', 'filterable' => true]),
            self::field(['name' => 'lift', 'kind' => 'boolean', 'filterable' => true]),
            self::field(['name' => 'note']),
            self::field(['name' => 'street', 'max_length' => 9, 'searchable' => true]),
        ];

        return self::parse([
            self::field(['name' => 'total', 'kind' => 'integer', 'filterable' => true]),
            self::field(['name' => 'must', 'kind' => 'integer', 'filterable' => true, 'required' => true, 'max' => 99]),
            self::field(['name' => 'price', 'kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'filterable' => true]),
            self::field(['name' => 'status', 'kind' => 'text', 'max_length' => 5, 'filterable' => true]),
            self::field(['name' => 'at', 'kind' => 'datetime', 'filterable' => true]),
            self::field(['name' => 'paid', 'kind' => 'boolean', 'filterable' => true]),
            self::field(['name' => 'note', 'kind' => 'text']),
            self::field(['name' => 'address', 'kind' => 'structure', 'fields' => $inner]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $inner]]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5, 'filterable' => true]]),
            self::field(['name' => 'words', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5]]),
            self::field(['name' => 'office', 'kind' => 'structure', 'required' => true, 'fields' => $inner]),
            self::field(['name' => 'title', 'max_length' => 9, 'searchable' => true]),
            self::field(['name' => 'names', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 9, 'searchable' => true]]),
        ])->fields;
    }
}
