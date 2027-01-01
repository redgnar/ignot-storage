<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Field\FieldPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** @phpstan-import-type Described from MigrationTestCase */
final class TransformationTest extends MigrationTestCase
{
    private const array ADDRESS = ['kind' => 'structure', 'fields' => ['street' => self::TEXT, 'town' => self::TEXT]];

    private const array ROWS = ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['title' => self::TEXT, 'size' => self::TEXT]]];

    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     * @param array<string, string> $expected each document by what it was
     */
    #[DataProvider('made')]
    public function testANewDocumentIsMade(array $former, array $new, array $steps, array $expected): void
    {
        // GIVEN
        $plan = self::plan($former, $new, $steps);

        foreach ($expected as $before => $after) {
            // WHEN
            $made = self::apply($plan, $before);

            // THEN
            self::assertSame([], self::findings($made->findings));
            self::assertSame($after, $made->content?->toJson());
            self::assertSame([], $made->emptied);
        }
    }

    #[TestWith([0, true])]
    #[TestWith([1, false])]
    public function testAnObjectIsNotLargerThanOneThatCanBeWritten(int $over, bool $passes): void
    {
        // GIVEN
        $plan = self::plan(['a' => self::TEXT, 'b' => self::TEXT], ['c' => self::TEXT, 'b' => self::TEXT], [['rename' => ['from' => 'a', 'to' => 'c']]]);
        $before = \sprintf('{"a":"%s","b":"/%s"}', str_repeat('😀', 1_000_000), str_repeat('a', 4 * 1024 * 1024 - 4_000_016 + $over));

        // WHEN
        $made = self::apply($plan, $before);

        // THEN
        self::assertSame([$passes, 4 * 1024 * 1024 + $over], [$made->content !== null, $made->bytes]);
        self::assertSame($passes ? [] : [' object.too_large' => 'An object has at most 4194304 bytes.'], self::findings($made->findings));
    }

    /** @return iterable<string, array{array<string, Described>, array<string, Described>, list<array<string, array<string, string>>>, array<string, string>}> */
    public static function made(): iterable
    {
        $a = self::TEXT;
        $all = [
            'a' => $a, 'i' => ['kind' => 'integer'], 'd' => ['kind' => 'decimal', 'precision' => 5, 'scale' => 2], 'b' => ['kind' => 'boolean'], 't' => ['kind' => 'datetime'],
            'u' => ['kind' => 'reference', 'to' => 'unit'], 'l' => ['kind' => 'list', 'of' => ['kind' => 'date']], 'address' => self::ADDRESS, 'rows' => self::ROWS,
        ];
        $full = '{"a":"é/\u2028","i":7,"d":1.5,"b":false,"t":"2026-01-01T10:00:00Z","u":"0195c1a2-7b3e-7f10-9c44-000000000001","l":["2026-01-02","2026-01-01"],"address":{"town":"Lublin"},"rows":[{"title":"x"},{"size":"y"}]}';
        $written = json_encode(json_decode($full), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_LINE_TERMINATORS);
        yield 'what stays is copied' => [$all + ['z' => $a], array_reverse($all), [['remove' => ['field' => 'z']]], [
            $full => '{"rows":[{"title":"x"},{"size":"y"}],"address":{"town":"Lublin"},"l":["2026-01-02","2026-01-01"],"u":"0195c1a2-7b3e-7f10-9c44-000000000001","t":"2026-01-01T10:00:00Z","b":false,"d":1.5,"i":7,' . substr($written, 1, (int) strpos($written, ',') - 1) . '}',
            '{"z":"x"}' => '{}',
        ]];
        yield 'names that change places' => [['a' => $a, 'b' => $a], ['a' => $a, 'b' => $a], [['rename' => ['from' => 'a', 'to' => 'b']], ['rename' => ['from' => 'b', 'to' => 'a']]], ['{"a":"1","b":"2"}' => '{"a":"2","b":"1"}', '{"a":"1"}' => '{"b":"1"}']];
        yield 'a new field under the name of one that got another' => [['a' => $a], ['a' => $a, 'b' => $a], [['rename' => ['from' => 'a', 'to' => 'b']]], ['{"a":"1"}' => '{"b":"1"}']];
        yield 'in a structure that has another name' => [['address' => self::ADDRESS], ['place' => ['kind' => 'structure', 'fields' => ['street' => $a, 'city' => $a]]], [['rename' => ['from' => 'address', 'to' => 'place']], ['rename' => ['from' => 'address.town', 'to' => 'place.city']]], ['{"address":{"street":"s","town":"t"}}' => '{"place":{"street":"s","city":"t"}}', '{}' => '{}']];
        yield 'in a list that has another name' => [['rows' => self::ROWS], ['lines' => ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['name' => $a, 'size' => ['kind' => 'integer']]]]], [['rename' => ['from' => 'rows', 'to' => 'lines']], ['rename' => ['from' => 'rows.title', 'to' => 'lines.name']], ['cast' => ['field' => 'lines.size']]], ['{"rows":[{"title":"x","size":"1"},{"size":"2"}]}' => '{"lines":[{"name":"x","size":1},{"size":2}]}', '{}' => '{}']];
        yield 'into a new structure and out of one' => [['a' => $a, 'address' => self::ADDRESS], ['p' => ['kind' => 'structure', 'fields' => ['a' => $a]], 'town' => $a], [['move' => ['from' => 'a', 'to' => 'p.a']], ['move' => ['from' => 'address.town', 'to' => 'town']], ['remove' => ['field' => 'address']]], ['{"a":"1","address":{"street":"s","town":"t"}}' => '{"p":{"a":"1"},"town":"t"}', '{"address":{"street":"s"}}' => '{}']];
        yield 'into a structure that is there, for an object without it' => [['a' => $a, 'address' => self::ADDRESS], ['address' => ['fields' => ['street' => $a, 'town' => $a, 'zip' => $a]] + self::ADDRESS], [['move' => ['from' => 'a', 'to' => 'address.zip']]], ['{"a":"1"}' => '{"address":{"zip":"1"}}', '{"a":"1","address":{"town":"t"}}' => '{"address":{"town":"t","zip":"1"}}']];
        yield 'a computed value makes no structure for an object without it' => [['address' => self::ADDRESS], ['address' => ['fields' => ['country' => $a + self::REQUIRED, 'street' => $a, 'town' => $a]] + self::ADDRESS], [['set' => ['field' => 'address.country', 'value' => '"PL"']]], ['{}' => '{}', '{"address":{"town":"t"}}' => '{"address":{"country":"PL","town":"t"}}']];
        yield 'also when nothing else is left in it' => [['p' => self::place(['x' => $a])], ['p' => self::place(['y' => $a])], [['remove' => ['field' => 'p.x']], ['set' => ['field' => 'p.y', 'value' => '"y"']]], ['{}' => '{}', '{"p":{"x":"x"}}' => '{"p":{"y":"y"}}']];
        yield 'nor beside what is moved there' => [['a' => $a], ['p' => ['kind' => 'structure', 'fields' => ['a' => $a + self::REQUIRED, 'b' => $a + self::REQUIRED]]], [['move' => ['from' => 'a', 'to' => 'p.a']], ['cast' => ['field' => 'p.a']], ['set' => ['field' => 'p.b', 'value' => '"x"']]], ['{}' => '{}', '{"a":"1"}' => '{"p":{"a":"1","b":"x"}}']];
        yield 'but a new one, when everything in it is computed' => [['a' => $a], ['a' => $a, 'p' => ['kind' => 'structure', 'fields' => ['b' => $a, 'c' => $a]]], [['set' => ['field' => 'p.b', 'value' => '"x"']], ['set' => ['field' => 'p.c', 'value' => 'old.a']]], ['{}' => '{"p":{"b":"x"}}']];
        yield 'and one that is required' => [['address' => self::ADDRESS], ['address' => ['fields' => ['country' => $a, 'street' => $a, 'town' => $a]] + self::REQUIRED + self::ADDRESS], [['cast' => ['field' => 'address']], ['set' => ['field' => 'address.country', 'value' => '"PL"']]], ['{}' => '{"address":{"country":"PL"}}']];
        yield 'and one that is required, with a value in a field that was there' => [['address' => self::ADDRESS], ['address' => self::REQUIRED + self::ADDRESS], [['set' => ['field' => 'address.town', 'value' => 'old.address.town ?? "?"']]], ['{}' => '{"address":{"town":"?"}}', '{"address":{"street":"s"}}' => '{"address":{"street":"s","town":"?"}}', '{"address":{"town":"t"}}' => '{"address":{"town":"t"}}']];
        yield 'values computed in every entry' => [['b' => $a, 'rows' => self::ROWS], ['b' => $a, 'rows' => ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['title' => $a, 'size' => $a, 'both' => $a]]]], [['set' => ['field' => 'rows.both', 'value' => 'old.rows.title ~ old.b']]], ['{"b":"!","rows":[{"title":"x"},{"title":"y"}]}' => '{"b":"!","rows":[{"title":"x","both":"x!"},{"title":"y","both":"y!"}]}', '{"rows":[{"size":"1"}]}' => '{"rows":[{"size":"1"}]}']];
        yield 'a list of one, for those that had a value' => [['a' => $a], ['b' => ['kind' => 'list', 'of' => $a]], [['rename' => ['from' => 'a', 'to' => 'b']], ['cast' => ['field' => 'b']]], ['{"a":"x"}' => '{"b":["x"]}', '{}' => '{}']];
        yield 'numbers as the field takes them' => [['a' => ['kind' => 'integer']], ['a' => ['kind' => 'integer'], 'half' => ['kind' => 'integer'], 'd' => ['kind' => 'decimal', 'precision' => 15, 'scale' => 0], 'x' => $a], [['set' => ['field' => 'half', 'value' => 'old.a * 0.5']], ['set' => ['field' => 'd', 'value' => 'old.a']], ['set' => ['field' => 'x', 'value' => '"x"']]], ['{"a":8}' => '{"a":8,"half":4,"d":8,"x":"x"}', '{"a":-199999999999998}' => '{"a":-199999999999998,"half":-99999999999999,"d":-199999999999998,"x":"x"}']];
    }

    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     * @param array<string, string> $expected
     */
    #[DataProvider('failing')]
    public function testWhatDoesNotPassSaysWhere(array $former, array $new, array $steps, string $before, array $expected): void
    {
        // WHEN
        $made = self::apply(self::plan($former, $new, $steps), $before);

        // THEN
        self::assertNull($made->content);
        self::assertSame($expected, self::findings($made->findings));
    }

    /** @return iterable<string, array{array<string, Described>, array<string, Described>, list<array<string, array<string, string>>>, string, array<string, string>}> */
    public static function failing(): iterable
    {
        $a = self::TEXT;
        $integer = ['kind' => 'integer'];

        yield 'everything at once' => [
            ['a' => $a, 'b' => $a, 'n' => $integer, 'rows' => self::ROWS],
            ['a' => $a + self::REQUIRED, 'c' => $integer, 'n' => $integer, 'q' => $integer + self::REQUIRED, 'o' => $integer, 'rows' => ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['title' => $a + ['max_length' => 2], 'size' => $a, 'part' => $integer]]]],
            [['cast' => ['field' => 'a']], ['rename' => ['from' => 'b', 'to' => 'c']], ['cast' => ['field' => 'c']], ['set' => ['field' => 'q', 'value' => '1 / old.n']], ['set' => ['field' => 'o', 'value' => '1.5']], ['cast' => ['field' => 'rows.title']], ['set' => ['field' => 'rows.part', 'value' => 'number(old.rows.size)']]],
            '{"b":"x","n":0,"rows":[{"title":"xy","size":"1"},{"title":"xyz","size":"z"}]}',
            [
                '/q migration.not_computed' => 'A number is divided by zero.',
                '/rows/1/part migration.not_computed' => 'A text is not a number, written like 12 or 12.5, of up to 15 digits.',
                '/a object.required' => 'The field has to have a value.',
                '/c mapping.type' => 'Expected int, got string.',
                '/o mapping.type' => 'Expected int, got float.',
                '/rows/1/title object.value_not_valid' => 'The text has more than 2 characters.',
            ],
        ];
        yield 'a value that was only computed wrongly' => [['n' => $integer], ['n' => $integer, 'q' => $integer], [['set' => ['field' => 'q', 'value' => '1 / old.n']]], '{"n":0}', ['/q migration.not_computed' => 'A number is divided by zero.']];
        yield 'a new structure that stays without what it needs' => [['a' => $a, 'b' => $a], ['p' => ['kind' => 'structure', 'fields' => ['a' => $a + self::REQUIRED, 'b' => $a]]], [['move' => ['from' => 'a', 'to' => 'p.a']], ['cast' => ['field' => 'p.a']], ['move' => ['from' => 'b', 'to' => 'p.b']]], '{"b":"x"}', ['/p/a object.required' => 'The field has to have a value.']];
    }

    public function testWhatDoesNotFitIsLeftOutAndCounted(): void
    {
        // GIVEN
        $choices = static fn(string ...$options): array => ['kind' => 'list', 'of' => ['kind' => 'choice', 'options' => $options]];
        $plan = self::plan(
            ['a' => self::TEXT, 'l' => $choices('x', 'y'), 'rows' => self::ROWS, 'z' => self::TEXT],
            ['a' => ['kind' => 'integer'], 'l' => $choices('x'), 'rows' => ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['title' => self::TEXT, 'size' => ['kind' => 'integer']]]], 'z' => self::TEXT],
            array_map(static fn(string $field): array => ['cast' => ['field' => $field, 'on_error' => 'null']], ['a', 'l', 'rows.size']),
        );

        // WHEN
        $all = self::apply($plan, '{"a":"x","l":["x","y"],"rows":[{"title":"t","size":"1"},{"title":"u","size":"x"},{"title":"v","size":"y"}],"z":"x"}');
        $none = self::apply($plan, '{"a":"1","l":["x"],"z":"x"}');
        $entry = self::apply($plan, '{"rows":[{"size":"x"}]}');

        // THEN
        self::assertSame('{"rows":[{"title":"t","size":1},{"title":"u"},{"title":"v"}],"z":"x"}', $all->content?->toJson());
        self::assertSame(['a', 'l', 'rows.size'], array_map(static fn(FieldPath $path): string => $path->value, $all->emptied));
        self::assertSame(['{"a":1,"l":["x"],"z":"x"}', []], [$none->content?->toJson(), $none->emptied]);
        // An entry is never dropped without a word.
        self::assertSame(['/rows/0 object.empty_entry' => 'An entry has to have a value.'], self::findings($entry->findings));
    }

    /**
     * @param list<array<string, array<string, string>>> $steps
     * @param array<string, string> $expected the content or the findings by what the object was
     */
    #[TestWith([[['cast' => ['field' => 'rows', 'on_error' => 'null']], ['cast' => ['field' => 'rows.size']]], ['[{"size":"12"},{"size":"x"}]' => '/rows/1/size mapping.type', '[{"size":"1"},{"size":"2"}]' => '{"z":"z","rows":[{"size":1},{"size":2}]}', '[{"size":"1"},{"size":"2"},{"size":"3"}]' => '{"z":"z"} rows']])]
    #[TestWith([[['cast' => ['field' => 'rows', 'on_error' => 'null']], ['cast' => ['field' => 'rows.size', 'on_error' => 'null']]], ['[{"title":"t","size":"12"},{"title":"t","size":"x"}]' => '{"z":"z","rows":[{"title":"t","size":12},{"title":"t"}]} rows.size']])]
    public function testAListIsLeftOutForItsOwnLimitsOnly(array $steps, array $expected): void
    {
        // GIVEN
        $former = ['max_items' => 3] + self::rows(['title' => self::TEXT, 'size' => self::TEXT]);
        $new = ['max_items' => 2] + self::rows(['title' => self::TEXT, 'size' => ['kind' => 'integer']]);
        $plan = self::plan(['z' => self::TEXT, 'rows' => $former], ['z' => self::TEXT, 'rows' => $new], $steps);

        foreach ($expected as $before => $after) {
            // WHEN
            $made = self::apply($plan, \sprintf('{"z":"z","rows":%s}', $before));

            // THEN
            self::assertSame($after, implode(' ', [$made->content?->toJson() ?? implode(' ', array_keys(self::findings($made->findings))), ...array_map(static fn(FieldPath $path): string => $path->value, $made->emptied)]));
        }
    }

    /**
     * @param array<string, Described> $new
     * @param list<string> $emptied
     */
    #[TestWith([['made' => self::TEXT], 'old.first ~ " " ~ old.last', '{"last":"Nowak"}', '{}', ['made']])]
    #[TestWith([['made' => self::TEXT], 'old.first == "x" ? "seven" : old.last', '{"last":"Nowak"}', '{}', ['made']])]
    #[TestWith([['made' => self::TEXT], 'old.first ~ " " ~ old.last', '{}', '{}', []])]
    #[TestWith([['made' => self::TEXT], 'null', '{"last":"Nowak"}', '{}', []])]
    #[TestWith([['made' => self::TEXT], 'old.rest.town', '{"last":"Nowak"}', '{}', []])]
    #[TestWith([['made' => self::TEXT], 'old.rest.town ?? old.last', '{"last":"Nowak"}', '{"made":"Nowak"}', []])]
    #[TestWith([['rest' => ['kind' => 'structure', 'fields' => ['town' => self::TEXT, 'made' => self::TEXT]]], 'old.last', '{"last":"Nowak"}', '{}', ['rest.made']])]
    #[TestWith([['rest' => ['kind' => 'structure', 'fields' => ['town' => self::TEXT, 'made' => self::TEXT]]], '"PL"', '{"last":"Nowak"}', '{}', []])]
    public function testAComputedValueThatComesToNothingIsCounted(array $new, string $formula, string $before, string $after, array $emptied): void
    {
        // GIVEN
        $rest = ['rest' => self::place(['town' => self::TEXT])];
        $isInside = isset($new['rest']);
        $plan = self::plan(['first' => self::TEXT, 'last' => self::TEXT] + $rest, $new + $rest, [['remove' => ['field' => 'first']], ['remove' => ['field' => 'last']], ['set' => ['field' => $isInside ? 'rest.made' : 'made', 'value' => $formula]]]);

        // WHEN
        $made = self::apply($plan, $before);

        // THEN
        self::assertSame($after, $made->content?->toJson());
        self::assertSame($emptied, array_map(static fn(FieldPath $path): string => $path->value, $made->emptied));
    }

    public function testThereIsAMostOfFindings(): void
    {
        // GIVEN
        $many = ['max_items' => ObjectContentParser::MAX_FINDINGS];
        $plan = self::plan(['rows' => self::ROWS + $many], ['rows' => $many + ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['title' => self::TEXT, 'size' => self::TEXT, 'a' => ['kind' => 'integer'], 'b' => ['kind' => 'integer']]]]], [['set' => ['field' => 'rows.a', 'value' => 'number(old.rows.title)']], ['set' => ['field' => 'rows.b', 'value' => 'number(old.rows.title)']]]);

        // WHEN
        $made = self::apply($plan, json_encode(['rows' => array_fill(0, ObjectContentParser::MAX_FINDINGS, ['title' => 'x'])], \JSON_THROW_ON_ERROR));

        // THEN
        self::assertCount(ObjectContentParser::MAX_FINDINGS, $made->findings);
        self::assertSame('/rows/0/a', $made->findings->errors[0]->pointer->toString());
    }

    public function testItSaysWhichFieldsAreCast(): void
    {
        // GIVEN
        $plan = self::plan(['a' => self::TEXT, 'b' => self::TEXT], ['a' => ['kind' => 'integer'], 'b' => self::TEXT], [['cast' => ['field' => 'a']]]);

        // THEN
        self::assertSame([true, false], [$plan->casts(new FieldPath('a')), $plan->casts(new FieldPath('b'))]);
        self::assertSame(['contract', 'contract'], [$plan->former->name->value, $plan->new->name->value]);
    }
}
