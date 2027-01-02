<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Access\SentContent;
use App\Domain\Access\TypeRule;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;

final class SentContentTest extends DefinitionTestCase
{
    private const array STORED = [
        'name' => 'Ada',
        'email' => 'ada@example.org',
        'born_on' => '1971-08-23',
        'size' => 1.5,
        'note' => 'secret',
        'short' => 'x',
        'tags' => ['a', 'b'],
        'phones' => [['number' => '01234567', 'kind' => 'home'], ['number' => '07654321']],
        'seat' => ['city' => 'Oslo', 'floor' => 3, 'code' => 'x1'],
        'room' => ['city' => 'Rome', 'floor' => 1],
    ];

    private const array FIELDS = ['name' => 'write', 'tags' => 'write', 'email' => 'mask', 'note' => 'hide', 'short' => 'mask', 'phones.number' => 'mask', 'seat' => 'write', 'seat.city' => 'write', 'seat.floor' => 'show', 'seat.code' => 'hide'];

    /**
     * @param array<string, mixed> $sent
     * @param array<string, mixed> $changed what of the stored content is another one afterwards
     */
    #[DataProvider('accepted')]
    public function testWhatIsNotTheirsStays(array $sent, array $changed): void
    {
        // WHEN
        $content = $this->over($sent, self::STORED);

        // THEN
        $expected = array_filter($changed + self::STORED, static fn(mixed $value): bool => $value !== null);
        self::assertTrue($content->equals(ObjectContentParser::parse($this->fields(), json_encode($expected, \JSON_THROW_ON_ERROR))), $content->toJson());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function accepted(): iterable
    {
        $mine = ['name' => 'Ada', 'tags' => ['a', 'b'], 'seat' => ['city' => 'Oslo']];

        yield 'nothing else is sent' => [$mine, []];
        yield 'what can be written' => [['name' => 'Eve', 'tags' => ['c'], 'seat' => ['city' => 'Bern']], ['name' => 'Eve', 'tags' => ['c'], 'seat' => ['city' => 'Bern', 'floor' => 3, 'code' => 'x1']]];
        yield 'what is left out is empty' => [['name' => 'Ada'], ['tags' => null, 'seat' => ['floor' => 3, 'code' => 'x1']]];
        yield 'an empty structure' => [['name' => 'Ada', 'tags' => null, 'seat' => null], ['tags' => null, 'seat' => ['floor' => 3, 'code' => 'x1']]];
        yield 'everything as it was read' => [$mine + ['email' => '….org', 'short' => null, 'born_on' => '1971-08-23', 'size' => 1.5, 'phones' => [['number' => '…4567', 'kind' => 'home'], ['number' => '…4321', 'kind' => null]], 'room' => ['city' => 'Rome', 'floor' => 1]], []];
        yield 'a part as it was read' => [['seat' => ['city' => 'Oslo', 'floor' => 3]] + $mine, []];
    }

    /**
     * @param array<string, mixed>|list<mixed> $sent
     * @param list<string> $findings
     */
    #[DataProvider('refused')]
    public function testWhatIsNotTheirsIsRefused(array $sent, array $findings): void
    {
        // WHEN
        $found = $this->findings($sent + ['name' => 'Ada', 'seat' => ['city' => 'Oslo']], self::STORED);

        // THEN
        self::assertSame($findings, $found);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function refused(): iterable
    {
        yield 'another value' => [['born_on' => '1971-08-24'], ['/born_on object.not_writable']];
        yield 'no value' => [['born_on' => null], ['/born_on object.not_writable']];
        yield 'what is no value of it' => [['born_on' => 5], ['/born_on object.not_writable']];
        yield 'what is no date' => [['born_on' => 'x'], ['/born_on object.not_writable']];
        yield 'the value behind a mask' => [['email' => 'ada@example.org'], ['/email object.not_writable']];
        yield 'another value than the one behind a mask' => [['email' => 'eve@example.org'], ['/email object.not_writable']];
        yield 'nothing instead of a mask' => [['email' => null], ['/email object.not_writable']];
        yield 'a hidden field and one that is not there' => [['note' => 'secret', 'nothing' => 'secret'], ['/note object.unknown_field', '/nothing object.unknown_field']];
        yield 'another entry' => [['phones' => [['number' => '…4567', 'kind' => 'home'], ['number' => '…4322']]], ['/phones object.not_writable']];
        yield 'an entry with something else in it' => [['phones' => [['number' => '…4567', 'kind' => 'home', 'x' => null], ['number' => '…4321']]], ['/phones object.not_writable']];
        yield 'an entry that is none' => [['phones' => [['number' => '…4567', 'kind' => 'home'], 'x']], ['/phones object.not_writable']];
        yield 'fewer entries' => [['phones' => [['number' => '…4567', 'kind' => 'home']]], ['/phones object.not_writable']];
        yield 'more entries' => [['phones' => [['number' => '…4567', 'kind' => 'home'], ['number' => '…4321'], ['number' => '…4321']]], ['/phones object.not_writable']];
        yield 'no list' => [['phones' => 'x'], ['/phones object.not_writable']];
        yield 'another structure' => [['room' => ['city' => 'Rome']], ['/room object.not_writable']];
        yield 'no structure' => [['room' => 'Rome'], ['/room object.not_writable']];
        yield 'parts that are not theirs' => [['seat' => ['city' => 'Oslo', 'floor' => 4, 'code' => 'x1', 'x' => 1]], ['/seat/floor object.not_writable', '/seat/code object.unknown_field', '/seat/x object.unknown_field']];
        yield 'no structure where one can be written' => [['seat' => 'Oslo'], ['/seat mapping.type']];
        yield 'everything at once, with what the type refuses' => [['name' => 5, 'born_on' => 'x', 'tags' => [null]], ['/born_on object.not_writable', '/name mapping.type', '/tags/0 object.empty_entry']];
    }

    public function testWhatHasNoValueIsReadAsNothing(): void
    {
        // WHEN
        $content = $this->over(['name' => 'Ada', 'email' => null, 'born_on' => null, 'phones' => [], 'room' => ['city' => null, 'floor' => null], 'seat' => ['floor' => null, 'city' => 'Oslo']], ['name' => 'Eve', 'note' => 'secret']);

        // THEN
        self::assertSame('{"name":"Ada","note":"secret","seat":{"city":"Oslo"}}', $content->toJson());
        self::assertSame(['/email object.not_writable', '/room object.not_writable', '/phones object.not_writable'], $this->findings(['email' => [], 'room' => ['city' => 'Rome'], 'phones' => [1]], ['name' => 'Eve'], order: ['email', 'room', 'phones']));
    }

    public function testANewObjectHasOnlyWhatCanBeWritten(): void
    {
        // THEN
        self::assertSame('{"name":"Ada"}', $this->over(['name' => 'Ada', 'born_on' => null], null)->toJson());
        self::assertSame(['/born_on object.not_writable', '/note object.unknown_field'], $this->findings(['born_on' => '1971-08-23', 'note' => 'x'], null));
    }

    /** Otherwise an answer would say whether something hidden is left in it. */
    public function testAStructureThatNeedsAValueCannotBeEmptiedWhateverIsHiddenInIt(): void
    {
        // GIVEN
        $rule = ['seat' => 'write', 'seat.city' => 'write', 'seat.floor' => 'hide', 'seat.code' => 'hide'];

        foreach ([['city' => 'Oslo', 'floor' => 3], ['city' => 'Oslo']] as $stored) {
            foreach ([null, (object) [], ['city' => null]] as $sent) {
                // THEN
                self::assertSame(['/seat/city object.required'], $this->findings(['seat' => $sent], ['seat' => $stored], $rule, ['city']));
                self::assertSame(['/seat object.required'], $this->findings(['seat' => $sent], ['seat' => $stored], $rule, ['seat']));
                self::assertStringNotContainsString('city', $this->over(['seat' => $sent], ['seat' => $stored], $rule)->toJson());
            }
        }

        // What is seen in it is no secret.
        self::assertSame('{"seat":{"floor":3}}', $this->over([], ['seat' => ['city' => 'Oslo', 'floor' => 3]], ['seat.floor' => 'show'] + $rule, ['seat'])->toJson());
        // Nothing was seen of it, so nothing was sent.
        self::assertSame('{"seat":{"code":"x"}}', $this->over(['seat' => null], ['seat' => ['code' => 'x']], $rule, ['seat'])->toJson());
        // With nothing closed in it, it is like any other.
        self::assertSame('{}', $this->over([], ['seat' => ['city' => 'Oslo']], ['seat' => 'write', 'seat.city' => 'write', 'seat.floor' => 'write', 'seat.code' => 'write'], ['city'])->toJson());
    }

    public function testANameThatIsANumberIsRefusedLikeAnyOther(): void
    {
        // THEN
        self::assertSame(['/7 object.unknown_field'], $this->findings([7 => 1], null));
    }

    public function testADocumentThatIsNoObjectIsRefusedLikeAnyOther(): void
    {
        foreach (['[]' => ' mapping.type', '{' => ' source.malformed_json', '[' . str_repeat('0,', ObjectContent::MAX_VALUES) . '0]' => ' object.too_many_values'] as $json => $finding) {
            try {
                // WHEN
                SentContent::over($this->rule(self::FIELDS), $this->fields(), null, $json);
                self::fail('It was accepted.');
            } catch (ObjectNotValid $refusal) {
                // THEN
                self::assertSame([$finding], self::named($refusal));
            }
        }
    }

    public function testNotEverythingWrongIsNamed(): void
    {
        // THEN
        self::assertCount(ObjectContentParser::MAX_FINDINGS, $this->findings(array_fill_keys(array_map(static fn(int $number): string => 'x' . $number, range(0, 1_500)), 1), null));
    }

    public function testTheWholeIsNotLargerThanAnObjectCanBe(): void
    {
        // GIVEN
        $fields = self::parse(array_map(static fn(string $name): \stdClass => self::field(['name' => $name]), ['a', 'b', 'c', 'd', 'e']))->fields;
        $rule = $this->rule(['a' => 'write', 'b' => 'write', 'c' => 'hide', 'd' => 'hide', 'e' => 'hide']);
        $long = str_repeat('x', 1_000_000);
        $stored = ObjectContentParser::parse($fields, json_encode(['c' => $long, 'd' => $long, 'e' => $long], \JSON_THROW_ON_ERROR));
        $left = ObjectContent::MAX_BYTES - 4_000_000 - \strlen('{"a":"","b":"","c":"","d":"","e":""}');
        $sent = static fn(int $more): string => json_encode(['a' => $long, 'b' => str_repeat('x', $left + $more)], \JSON_THROW_ON_ERROR);

        // THEN
        self::assertSame(ObjectContent::MAX_BYTES, \strlen(SentContent::over($rule, $fields, $stored, $sent(0))->toJson()));

        try {
            // WHEN
            SentContent::over($rule, $fields, $stored, $sent(1));
            self::fail('It was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertSame([' object.too_large'], self::named($refusal));
        }
    }

    public function testTheWholeHasNotMoreValuesThanAnObjectCanHave(): void
    {
        // GIVEN
        $parts = array_map(static fn(int $number): string => 'n' . $number, range(1, 25));
        $list = static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => array_map(static fn(string $part): \stdClass => self::field(['name' => $part, 'kind' => 'integer']), $parts)]]);
        $fields = self::parse([$list('mine'), $list('hidden')])->fields;
        $rule = $this->rule(['mine' => 'write', 'hidden' => 'hide']);
        $entries = static fn(int $count): array => array_fill(0, $count, array_fill_keys($parts, 1));
        $stored = ObjectContentParser::parse($fields, json_encode(['hidden' => $entries(1000)], \JSON_THROW_ON_ERROR));
        $document = static fn(int $count): string => json_encode(['mine' => $entries($count)], \JSON_THROW_ON_ERROR);

        // THEN: 26 for each entry, and the object, two lists and a comma around them
        self::assertSame(ObjectContent::MAX_VALUES, ObjectContentParser::countValues(SentContent::over($rule, $fields, $stored, $document(923))->toJson()));

        // THEN
        $this->expectException(ObjectNotValid::class);

        // WHEN
        SentContent::over($rule, $fields, $stored, $document(924));
    }

    /**
     * @param array<array-key, mixed> $sent
     * @param array<string, mixed>|null $stored
     * @param array<string, string> $fields
     * @param list<string> $required
     */
    private function over(array $sent, ?array $stored, array $fields = self::FIELDS, array $required = []): ObjectContent
    {
        $type = $this->fields($required);

        return SentContent::over($this->rule($fields), $type, $stored === null ? null : ObjectContentParser::parse($type, json_encode((object) $stored, \JSON_THROW_ON_ERROR)), json_encode((object) $sent, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<array-key, mixed> $sent
     * @param array<string, mixed>|null $stored
     * @param array<string, string> $fields
     * @param list<string> $required
     * @param list<string> $order
     *
     * @return list<string>
     */
    private function findings(array $sent, ?array $stored, array $fields = self::FIELDS, array $required = [], array $order = []): array
    {
        try {
            self::fail($this->over($sent, $stored, $fields, $required)->toJson());
        } catch (ObjectNotValid $refusal) {
            $found = self::named($refusal);
            $place = static fn(string $finding): int|false => array_search(substr(explode(' ', $finding)[0], 1), $order, true);
            usort($found, static fn(string $one, string $other): int => $place($one) <=> $place($other));

            return $found;
        }
    }

    /** @return list<string> */
    private static function named(ObjectNotValid $refusal): array
    {
        return array_map(static fn(MappingError $one): string => $one->pointer->toString() . ' ' . $one->code, $refusal->findings->errors);
    }

    /** @param array<string, string> $fields */
    private function rule(array $fields): TypeRule
    {
        $profile = json_encode(['description' => 'A.', 'types' => ['person' => ['classifications' => ['public' => 'show'], 'fields' => $fields]]], \JSON_THROW_ON_ERROR);

        return new AccessDocuments()->profile($profile)->named(new ProfileName('writer'))->types->of(new TypeName('person')) ?? self::fail('There is no rule.');
    }

    /** @param array<mixed> $about */
    private static function fieldOf(string $name, array $about, bool $isRequired): \stdClass
    {
        return (object) ($about + ['name' => $name, 'kind' => 'text', 'classification' => 'public', 'description' => 'A field.'] + ($isRequired ? ['required' => true] : []));
    }

    /** @param list<string> $required */
    private function fields(array $required = []): Fields
    {
        $field = static fn(string $name, array $about = []): \stdClass => self::fieldOf($name, $about, \in_array($name, $required, true));
        $place = [$field('city'), $field('floor', ['kind' => 'integer']), $field('code')];
        $texts = ['kind' => 'list', 'of' => ['kind' => 'text']];

        return self::parse([
            $field('name'), $field('email'), $field('born_on', ['kind' => 'date']), $field('size', ['kind' => 'decimal', 'precision' => 5, 'scale' => 2]), $field('note'), $field('short'), $field('tags', $texts),
            $field('phones', ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$field('number'), $field('kind')]]]),
            $field('seat', ['kind' => 'structure', 'fields' => $place]),
            $field('room', ['kind' => 'structure', 'fields' => $place]),
        ])->fields;
    }
}
