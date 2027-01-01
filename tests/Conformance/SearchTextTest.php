<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\ListParameters;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;

/** Every test ends with a look at all the folded columns, see notFolded(). */
final class SearchTextTest extends ObjectsConformanceTestCase
{
    private const array TEXT = ['kind' => 'text', 'max_length' => 255, 'searchable' => true, 'classification' => 'public', 'description' => 'A field.'];

    private const array FIELDS = [
        ['name' => 'name'] + self::TEXT,
        ['name' => 'number', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'city'] + self::TEXT]],
        ['name' => 'words', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 255, 'searchable' => true]],
        ['name' => 'parts', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [['name' => 'note'] + self::TEXT]]],
    ];

    public function testAPartIsFoundWhateverItsCaseAndAccents(): void
    {
        // GIVEN
        $this->define('unit', self::FIELDS);
        $texts = [
            1 => 'Łódź Fabryczna', 2 => 'Zolw', 3 => "Z\u{307}o\u{301}l\u{301}w", 4 => 'Straße', 5 => 'ISTANBUL', 6 => 'ıstanbul İ', 7 => 'Ærø', 8 => '100% _a\\b!c\'d"e',
            9 => '100 Xa/b', 10 => 'Ёлка', 11 => 'ΟΔΟΣ', 12 => '', 13 => str_repeat('ß', 255), 14 => "\u{1F4C4} a  b ", 15 => null,
        ];

        foreach ($texts as $number => $text) {
            $this->write($this->connection, 'unit', $number, json_encode(['name' => $text, 'number' => $number, 'place' => ['city' => $text], 'words' => $text === null ? [] : ['x', $text], 'parts' => [...$text === null ? [] : [['note' => $text]], ['note' => 'y']]], \JSON_THROW_ON_ERROR));
        }

        foreach ([
            'lodz' => [1], 'ŁÓDŹ f' => [1], 'żółw' => [2, 3], "zo\u{301}l" => [2, 3], 'STRASSE' => [4], 'aß' => [4], 'istanbul' => [5, 6], 'İSTANBUL' => [5, 6], 'aero' => [7], 'æ' => [7],
            '%' => [8], '_' => [8], '0% _' => [8], '\\\\' => [8], '\\\\b' => [8], '!' => [8], '!c' => [8], '\\\'d' => [8], '"' => [8], '"e' => [8], '_a_b' => [], '%%' => [], '100' => [8, 9],
            'елка' => [10], 'οδος' => [11], 'οδοσ' => [11], str_repeat('s', 255) => [13], str_repeat('ß', 255) => [13], "\u{1F4C4}" => [14], '  ' => [14], 'b ' => [14], 'nobody has it' => [],
        ] as $part => $expected) {
            foreach (['name', 'place.city', 'words', 'parts.note'] as $field) {
                // WHEN
                $filter = \sprintf("%s contains '%s'", $field, $part);

                // THEN
                self::assertSame($expected, $this->found($filter), $filter);
                self::assertSame(array_values(array_diff(array_keys($texts), $expected)), $this->found(\sprintf('not (%s)', $filter)), $filter);
            }
        }

        self::assertSame([2, 3, 5], $this->found("name contains 'zolw' or name contains 'stan' and place.city contains 'bul' and number < 6"));
        self::assertSame([3], $this->found("not (name contains 'lodz' or not (name contains 'zolw')) and number != 2"));
        self::assertSame([3, 2], $this->found("name contains 'zolw'", '-number'));
        // Two conditions can be met by two entries.
        self::assertSame([2, 3], $this->found("parts.note contains 'y' and parts.note contains 'zol'"));
    }

    public function testEveryWayToWriteAnObjectFoldsItsTexts(): void
    {
        // GIVEN
        $this->define('book', [['name' => 'a', 'kind' => 'integer']]);
        $this->define('unit', [...self::FIELDS, ['name' => 'book', 'kind' => 'reference', 'to' => 'book', 'on_delete' => 'clear']], versioned: true);
        $this->write($this->connection, 'book', 50, '{}');
        $content = static fn(string $text): string => \sprintf('{"name":"%1$s","book":"%2$s","place":{"city":"%1$s"},"words":["%1$s","x"],"parts":[{"note":"%1$s"}]}', $text, self::id(50));
        $everywhere = static fn(string $part): string => implode(' and ', array_map(static fn(string $field): string => \sprintf("%s contains '%s'", $field, $part), ['name', 'place.city', 'words', 'parts.note']));

        // WHEN
        $this->write($this->connection, 'unit', 1, $content('Żółw'));

        // THEN
        self::assertSame([1], $this->found($everywhere('zolw')));

        // WHEN
        $this->write($this->connection, 'unit', 1, $content('Gęś'));

        // THEN
        self::assertSame([[], [1]], [$this->found("name contains 'zolw' or place.city contains 'zolw' or words contains 'zolw' or parts.note contains 'zolw'"), $this->found($everywhere('ges'))]);

        // WHEN
        $this->delete($this->connection, 'book', 50);

        // THEN
        self::assertSame([1], $this->found($everywhere('ges') . ' and book == null'));
        self::assertSame([], $this->notFolded());

        // WHEN
        $this->write($this->connection, 'unit', 1, '{}');

        // THEN
        self::assertSame([], $this->found("name contains 'e' or place.city contains 'e' or words contains 'e' or parts.note contains 'e'"));
        self::assertSame([], $this->notFolded());

        // WHEN
        $this->restore('unit', 1, 3, 'anna', '13:00:00');

        // THEN
        self::assertSame([1], $this->found($everywhere('ges')));

        // WHEN
        $this->delete($this->connection, 'unit', 1);
        $this->restore('unit', 1, 1 + 2, 'anna', '14:00:00');

        // THEN
        self::assertSame('{"name":"Gęś"', substr((string) $this->contentOf('unit', 1), 0, 15));
        self::assertSame([], $this->notFolded());
    }

    public function testAProfileShowsWhatItsSearchFinds(): void
    {
        // GIVEN
        $this->define('unit', self::FIELDS);
        $this->write($this->connection, 'unit', 1, '{"name":"Łódź","number":1}');
        $this->write($this->connection, 'unit', 2, '{"name":"Lublin","number":2}');
        $this->write($this->connection, 'unit', 3, '{"number":3}');

        foreach (["name contains 'lodz'" => [1], "not (name contains 'lodz')" => [2, 3]] as $rows => $expected) {
            // WHEN
            $page = $this->listObjects()(Readers::with(['unit' => $rows]), new TypeName('unit'), new ListParameters('', '', '', '', new PageSize(10)));

            // THEN
            self::assertSame($expected, self::numbers($page->objects));
        }
    }

    /** @return list<int> */
    private function found(string $filter, string $sort = ''): array
    {
        return self::numbers($this->listObjects()($this->everybody(), new TypeName('unit'), new ListParameters('', $filter, $sort, '', new PageSize(50)))->objects);
    }

    /**
     * @param iterable<ShownObject> $objects
     *
     * @return list<int>
     */
    private static function numbers(iterable $objects): array
    {
        $numbers = [];

        foreach ($objects as $object) {
            $numbers[] = (int) substr($object->view->id->value, -12);
        }

        return $numbers;
    }
}
