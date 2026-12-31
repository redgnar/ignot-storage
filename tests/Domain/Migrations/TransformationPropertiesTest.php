<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Objects\ObjectContentParser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What holds for any definition and any object, tried with made-up ones that are the same every time.
 *
 * @phpstan-import-type Described from MigrationTestCase
 */
final class TransformationPropertiesTest extends MigrationTestCase
{
    private const array SIMPLE = [
        ['kind' => 'text'],
        ['kind' => 'integer'],
        ['kind' => 'decimal', 'precision' => 12, 'scale' => 3],
        ['kind' => 'boolean'],
        ['kind' => 'date'],
        ['kind' => 'datetime'],
        ['kind' => 'choice', 'options' => ['x', 'y']],
        ['kind' => 'reference', 'to' => 'unit'],
    ];

    /** @return iterable<array{int}> */
    public static function seeds(): iterable
    {
        foreach (range(1, 10) as $seed) {
            yield [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testNewNamesAndPlacesLoseNothing(int $seed): void
    {
        // GIVEN
        mt_srand($seed);
        $before = $after = $moved = $there = $back = [];

        foreach (range(1, mt_rand(2, 9)) as $number) {
            $field = self::anyField();
            $before['a' . $number] = $field;

            if (mt_rand(0, 2) === 0) {
                $after['a' . $number] = $field;
            } else {
                $after['b' . $number] = $field;
                $there[] = ['rename' => ['from' => 'a' . $number, 'to' => 'b' . $number]];
                $back[] = ['rename' => ['from' => 'b' . $number, 'to' => 'a' . $number]];
            }
        }

        foreach (range(1, mt_rand(1, 4)) as $number) {
            $field = self::SIMPLE[array_rand(self::SIMPLE)];
            $before['m' . $number] = $moved['m' . $number] = $field;
            $there[] = ['move' => ['from' => 'm' . $number, 'to' => 'place.m' . $number]];
            $back[] = ['move' => ['from' => 'place.m' . $number, 'to' => 'm' . $number]];
        }

        $after['place'] = self::place($moved);
        $back[] = ['remove' => ['field' => 'place']];
        $object = self::anyObject($before);

        // WHEN
        $made = self::apply(self::plan($before, $after, self::shuffled($there)), $object);
        $again = self::apply(self::plan($before, $after, $there), $object);

        // THEN
        self::assertNotNull($made->content, implode(' ', self::findings($made->findings)));
        self::assertSame([[], []], [$made->findings->errors, $made->emptied]);
        self::assertSame($made->content->toJson(), $again->content?->toJson());
        self::assertTrue($made->content->equals(ObjectContentParser::parse(self::definition($after)->fields, $made->content->toJson())));
        self::assertSame(
            ObjectContentParser::parse(self::definition($before)->fields, $object)->toJson(),
            self::apply(self::plan($after, $before, $back), $made->content->toJson())->content?->toJson(),
        );
    }

    #[DataProvider('seeds')]
    public function testAValueThatBecomesATextBecomesItselfAgain(int $seed): void
    {
        // GIVEN
        mt_srand($seed);

        foreach (self::SIMPLE as $field) {
            if ($field['kind'] === 'text' || $field['kind'] === 'reference') {
                continue;
            }

            $object = json_encode(['a' => self::anyValue($field)], \JSON_THROW_ON_ERROR);
            $cast = [['cast' => ['field' => 'a']]];

            // WHEN
            $text = self::apply(self::plan(['a' => $field], ['a' => self::TEXT], $cast), $object)->content?->toJson();
            $again = self::apply(self::plan(['a' => self::TEXT], ['a' => $field], $cast), (string) $text)->content;

            // THEN
            self::assertNotNull($again);
            self::assertTrue($again->equals(ObjectContentParser::parse(self::definition(['a' => $field])->fields, $object)), $object . ' became ' . $text);
        }
    }

    #[DataProvider('seeds')]
    public function testWhateverIsCastTheAnswerIsADocumentOfTheNewDefinitionOrSaysWhere(int $seed): void
    {
        // GIVEN
        mt_srand($seed);
        $texts = ['12', '012', '1.5', '-1.500', '1e5', '2026-02-29', '2026-02-28', '2026-02-28T10:00:00+02:00', 'true', 'x', 'z', '', ' 1', '99999999999999999999'];

        foreach (['reject', 'null'] as $onError) {
            foreach (self::SIMPLE as $field) {
                if ($field['kind'] === 'text' || $field['kind'] === 'reference') {
                    continue;
                }

                $before = ['a' => self::TEXT, 'l' => ['kind' => 'list', 'of' => self::TEXT]];
                $after = ['a' => $field, 'l' => ['kind' => 'list', 'of' => $field]];
                $plan = self::plan($before, $after, [['cast' => ['field' => 'a', 'on_error' => $onError]], ['cast' => ['field' => 'l', 'on_error' => $onError]]]);

                // WHEN
                $made = self::apply($plan, json_encode(['a' => $texts[array_rand($texts)], 'l' => array_map(static fn(): string => $texts[array_rand($texts)], range(1, 3))], \JSON_THROW_ON_ERROR));

                // THEN
                self::assertSame($made->content === null, !$made->findings->isEmpty());
                self::assertTrue($onError === 'reject' ? $made->emptied === [] : $made->content !== null);

                foreach ($made->findings as $finding) {
                    self::assertContains($finding->pointer->segments[0], ['a', 'l']);
                }

                if ($made->content !== null) {
                    self::assertTrue($made->content->equals(ObjectContentParser::parse(self::definition($after)->fields, $made->content->toJson())));
                }
            }
        }
    }

    /** @return Described */
    private static function anyField(): array
    {
        $simple = self::SIMPLE[array_rand(self::SIMPLE)];

        return match (mt_rand(0, 3)) {
            0 => ['kind' => 'list', 'of' => $simple],
            1 => self::rows(['x' => $simple, 'y' => self::TEXT]),
            2 => self::place(['x' => $simple, 'y' => self::TEXT]),
            default => $simple,
        };
    }

    /** @param array<string, Described> $fields */
    private static function anyObject(array $fields): string
    {
        $object = [];

        foreach ($fields as $name => $field) {
            if (mt_rand(0, 3) > 0) {
                $object[$name] = self::anyValue($field);
            }
        }

        return json_encode((object) $object, \JSON_THROW_ON_ERROR);
    }

    /** @param Described $field */
    private static function anyValue(array $field): mixed
    {
        /** @var Described $of */
        $of = $field['of'] ?? [];
        /** @var array<string, Described> $fields */
        $fields = $field['fields'] ?? [];

        return match ($field['kind']) {
            'text' => ['', 'é/"', "\u{1F4C4}\n", 'null'][mt_rand(0, 3)],
            'integer' => mt_rand(-10, 10) * 10 ** mt_rand(0, 17),
            'decimal' => mt_rand(-999_999, 999_999) / 1000,
            'boolean' => mt_rand(0, 1) === 1,
            'date' => \sprintf('%04d-02-%02d', mt_rand(1, 9999), mt_rand(1, 28)),
            'datetime' => \sprintf('%04d-02-%02dT%02d:00:00%s', mt_rand(1000, 9998), mt_rand(1, 28), mt_rand(0, 23), ['Z', '+14:00', '-09:30'][mt_rand(0, 2)]),
            'choice' => ['x', 'y'][mt_rand(0, 1)],
            'reference' => \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', mt_rand()),
            'list' => array_map(static fn(): mixed => self::anyValue($of), range(1, mt_rand(1, 4))),
            default => array_map(self::anyValue(...), $fields),
        };
    }

    /**
     * @param list<array<string, array<string, string>>> $steps
     *
     * @return list<array<string, array<string, string>>>
     */
    private static function shuffled(array $steps): array
    {
        usort($steps, static fn(): int => mt_rand(-1, 1));

        return $steps;
    }
}
