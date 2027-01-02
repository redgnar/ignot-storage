<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Advice;

use App\Application\Access\VisibleType;
use App\Application\Diagnostics\Advice\AdviseOnType;
use App\Application\Diagnostics\Advice\SlowList;
use App\Application\Diagnostics\Advice\TypeAdvice;
use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\CountedShapes;
use App\Application\Diagnostics\Shape\ListShape;
use App\Application\Diagnostics\Shape\ShapeReading;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Diagnostics\Fake\FixedAmounts;
use App\Tests\Application\Diagnostics\Fake\FixedCounts;
use App\UserInterface\Console\LookupJson;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AdviseOnTypeTest extends TestCase
{
    private string $since = '2027-01-19';

    private FixedCounts $counts;

    private FixedAmounts $amounts;

    private InMemoryProfiles $profiles;

    protected function setUp(): void
    {
        $this->counts = new FixedCounts();
        $this->amounts = new FixedAmounts();
        $this->profiles = new InMemoryProfiles(new InMemoryTokens());
    }

    #[TestWith(["status == 'a' and unit == 1", 'ends_on', 'status,unit|ends_on'])]
    #[TestWith(["status == 'a' and unit == 1", '-ends_on', 'status,unit|ends_on'])]
    #[TestWith(["status == 'a' and ends_on < '2027-01-01' and ends_on != null", 'ends_on', 'status|ends_on'])]
    #[TestWith(["status == 'a' and unit == 1", '', 'status,unit|'])]
    #[TestWith(["status == 'a' and unit == 1 and id != '0195c1a2-7b3e-7f10-9c44-00000000000a'", 'ends_on', 'status,unit|ends_on'])]
    #[TestWith(["status == 'a' and unit == 1", 'unit', 'status,unit|'])]
    #[TestWith(["status == 'a' and unit == 1 and unit < 5", 'ends_on', 'status,unit|ends_on'])]
    public function testAListGetsTheLookupThatServesAllOfIt(string $filter, string $sort, string $lookup): void
    {
        // WHEN
        $advice = $this->advise(self::type(), $this->shape($filter, $sort));

        // THEN
        self::assertSame([$lookup], self::proposed($advice));
        self::assertSame([$lookup], self::sent($advice));
    }

    #[TestWith(["status == 'a'", '', 'served_already', null])]
    #[TestWith(["id in ['0195c1a2-7b3e-7f10-9c44-00000000000a'] and status in ['a', 'b'] and payment.times == 1", 'ends_on', 'served_already', null])]
    #[TestWith(["id == '0195c1a2-7b3e-7f10-9c44-00000000000a' or status == 'a'", 'ends_on', 'not_one_value', '(id in ? or status == ?)'])]
    #[TestWith(['', 'ends_on', 'served_already', null])]
    #[TestWith(['', '', 'served_already', null])]
    #[TestWith(["status in ['a', 'b'] and unit == 1", 'ends_on', 'not_one_value', 'status in ?'])]
    #[TestWith(["status == 'a' and unit != 1", 'ends_on', 'not_one_value', '(unit != ? or unit == null)'])]
    #[TestWith(["status == 'a' and ends_on == null", 'unit', 'not_one_value', 'ends_on == null'])]
    #[TestWith(["status == 'a' and ends_on != null", 'unit', 'range_in_other_order', 'ends_on != null'])]
    #[TestWith(["status == 'a' or unit == 1", 'ends_on', 'not_one_value', '(status == ? or unit == ?)'])]
    #[TestWith(["status == 'a' and tags == 'x'", 'ends_on', 'not_one_value', 'some(tags == ?)'])]
    #[TestWith(["unit == 1 and ends_on < '2027-01-01'", '', 'range_in_other_order', 'ends_on < ?'])]
    #[TestWith(["unit == 1 and payment.times == 1", 'ends_on', 'inside_a_part', 'payment.times == ?'])]
    #[TestWith(['unit == 1', 'payment.times', 'inside_a_part', 'payment.times'])]
    #[TestWith(["status == 'a' and unit == 1 and year == 2 and name == 'x'", '', 'too_many_fields', null])]
    #[TestWith(["name == 'a' and title == 'b' and status == 'a'", 'code', 'too_long', null])]
    #[TestWith(["title contains 'a'", '', 'part_of_a_text', 'title contains ?'])]
    #[TestWith(["status == 'a' and unit != 1 and title contains 'a'", 'ends_on', 'part_of_a_text', 'title contains ?'])]
    #[TestWith(["status == 'a' or not (title contains 'a')", 'payment.times', 'part_of_a_text', '(not (title contains ?) or status == ?)'])]
    public function testWhereNoLookupServesAllOfItNoneIsProposed(string $filter, string $sort, string $why, ?string $condition): void
    {
        // WHEN
        $advice = $this->advise(self::type(), $this->shape($filter, $sort));

        // THEN
        self::assertSame([[$why, $condition]], self::obstacles($advice));
        self::assertNull($advice->toSend);
    }

    public function testAListOfOneUniqueObjectNeedsNoLookup(): void
    {
        // GIVEN
        $list = $this->shape("status == 'a' and unit == 1 and year == 2", 'ends_on');

        // THEN
        self::assertSame([['served_already', null]], self::obstacles($this->advise(self::type(unique: '[["unit", "year"]]'), $list)));
        self::assertSame([], self::obstacles($this->advise(self::type(unique: '[["unit", "code"]]'), $list)));
    }

    public function testWhatIsUniqueHasToBeFilterable(): void
    {
        // GIVEN
        $this->since = '2026-12-01';

        // WHEN
        $advice = $this->advise(self::type(unique: '[["unit", "year"], ["code"]]'), $this->shape("status == 'a'", 'ends_on', typical: 0.01));

        // THEN
        self::assertSame(['name', 'title', 'tags', 'payment.times'], array_map(static fn(FieldPath $one): string => $one->value, $advice->unusedFields));
    }

    public function testASearchUsesNoIndex(): void
    {
        // GIVEN
        $this->since = '2026-12-01';

        // WHEN
        $advice = $this->advise(self::type('[{"equal": ["title"], "sort": "unit"}]'), $this->shape("title contains 'a' and unit == 1", '', typical: 0.01));

        // THEN
        self::assertCount(1, $advice->unusedLookups);
        self::assertCount(1, $advice->lists);
        self::assertSame([], $this->advise(self::type(without: 'title'), $this->shape("title contains 'a'", ''))->lists);
        self::assertSame([], $this->advise(self::type(notSearchable: 'title'), $this->shape("title contains 'a'", ''))->lists);
    }

    public function testTheConditionOfAProfileIsAPartOfTheList(): void
    {
        self::assertSame(['status,unit|ends_on'], self::proposed($this->advise(self::type(), $this->shape("status == 'a'", 'ends_on', 'unit == 1'))));
    }

    #[TestWith(['[{"equal": ["unit", "status"], "sort": "ends_on"}]', 'served_already'])]
    #[TestWith(['[{"equal": ["unit", "status", "ends_on"]}]', 'served_already'])]
    #[TestWith(['[{"equal": ["unit", "status", "year"]}]', null])]
    #[TestWith(['[{"equal": ["unit"], "sort": "ends_on"}]', null])]
    public function testALookupThatIsThereIsNotProposedAgain(string $lookups, ?string $why): void
    {
        // WHEN
        $advice = $this->advise(self::type($lookups), $this->shape("status == 'a' and unit == 1", 'ends_on'));

        // THEN
        self::assertSame($why === null ? [] : [[$why, null]], self::obstacles($advice));
        self::assertSame($why === null ? 2 : null, $advice->toSend === null ? null : \count($advice->toSend));
    }

    public function testOneLookupServesSeveralListsAndBeginsWithTheFieldThatMostOfThemCompare(): void
    {
        // WHEN
        $advice = $this->advise(
            self::type('[{"equal": ["unit"], "sort": "year"}]'),
            $this->shape("status == 'a' and unit == 1", 'ends_on', calls: 30),
            $this->shape("status == 'a' and unit == 1 and ends_on > '2027-01-01'", '-ends_on', calls: 50),
            $this->shape('unit == 1', 'ends_on', calls: 40),
        );

        // THEN
        self::assertSame(['unit,status|ends_on', 'unit|ends_on', 'unit,status|ends_on'], self::proposed($advice));
        self::assertSame(['unit|year', 'unit,status|ends_on', 'unit|ends_on'], self::sent($advice));
    }

    public function testATypeHasNoMoreLookupsThanItMay(): void
    {
        // GIVEN
        $lookups = [];

        foreach (['status', 'year', 'ends_on'] as $equal) {
            foreach (['unit', 'name', 'status', 'year'] as $sort) {
                if ($equal !== $sort) {
                    $lookups[] = ['equal' => [$equal], 'sort' => $sort];
                }
            }
        }

        // WHEN
        $advice = $this->advise(self::type(json_encode(\array_slice($lookups, 0, 7), \JSON_THROW_ON_ERROR)), $this->shape('unit == 1', 'ends_on', calls: 60), $this->shape('unit == 1', 'name', calls: 50));

        // THEN
        self::assertSame(['unit|ends_on', null], array_map(static fn(SlowList $one): ?string => $one->advice->lookup === null ? null : self::inWords(LookupJson::one($one->advice->lookup)), $advice->slow));
        self::assertSame([['no_room', null]], self::obstacles($advice));
        self::assertCount(8, $advice->toSend ?? []);
    }

    public function testFewCallsLeadToNoAdvice(): void
    {
        // WHEN
        $few = $this->advise(self::type(), $this->shape("status == 'a' and unit == 1", 'ends_on', calls: 19));
        $enough = $this->advise(self::type(), $this->shape("status == 'a' and unit == 1", 'ends_on', calls: 20));

        // THEN
        self::assertSame([0, 1, null], [\count($few->slow), $few->tooFew, $few->toSend]);
        self::assertSame([1, 0], [\count($enough->slow), $enough->tooFew]);
    }

    public function testAListIsSlowFromAFifthOfASecondOn(): void
    {
        self::assertCount(0, $this->advise(self::type(), $this->shape('unit == 1', 'ends_on', typical: 0.199))->slow);
        self::assertCount(1, $this->advise(self::type(), $this->shape('unit == 1', 'ends_on', typical: 0.2))->slow);
    }

    public function testOfFewObjectsNoneNeedsALookup(): void
    {
        // GIVEN
        $this->amounts->objects = 9_999;

        // THEN
        self::assertSame([['few_objects', null]], self::obstacles($this->advise(self::type(), $this->shape("status == 'a' and unit == 1", 'ends_on'))));

        // WHEN
        $this->amounts->objects = 10_000;

        // THEN
        self::assertSame([], self::obstacles($this->advise(self::type(), $this->shape("status == 'a' and unit == 1", 'ends_on'))));
    }

    public function testATypeThatMigratesIsLeftAlone(): void
    {
        // GIVEN
        $this->since = '2026-12-01';
        $type = self::type('[{"equal": ["unit"], "sort": "year"}]');
        $type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-000000000002'));

        // WHEN
        $advice = $this->advise($type, $this->shape("status == 'a' and unit == 1", 'ends_on'));

        // THEN
        self::assertSame([['migrating', null]], self::obstacles($advice));
        self::assertSame([0, [], null], [\count($advice->unusedLookups), $advice->unusedFields, $advice->toSend]);
    }

    public function testAListThatNamesAFieldThatIsGoneIsNoList(): void
    {
        // GIVEN
        $gone = $this->shape("status == 'a' and unit == 1", 'ends_on');

        // WHEN
        $advice = $this->advise(self::type(without: 'unit'), $gone);
        $another = $this->advise(self::type(notFilterable: 'ends_on'), $gone);

        // THEN
        self::assertSame([[], []], [$advice->lists, $advice->slow]);
        self::assertSame([[], []], [$another->lists, $another->slow]);
    }

    public function testWhatNobodyUsesIsNamed(): void
    {
        // GIVEN
        $this->since = '2026-12-01';
        $this->saveProfile("name == 'x'");

        // WHEN
        $advice = $this->advise(
            self::type('[{"equal": ["unit"], "sort": "year"}, {"equal": ["status"], "sort": "ends_on"}]'),
            $this->shape("status == 'a' and tags == 'x'", 'ends_on', typical: 0.01),
            $this->shape('unit == 1', '', typical: 0.01),
        );

        // THEN
        self::assertSame(['unit|year'], array_map(self::inWords(...), array_map(LookupJson::one(...), iterator_to_array($advice->unusedLookups, false))));
        self::assertSame(['code', 'title', 'payment.times'], array_map(static fn(FieldPath $one): string => $one->value, $advice->unusedFields));
        self::assertSame(['status|ends_on'], self::sent($advice));
    }

    public function testWhatNobodySearchesIsNamed(): void
    {
        // GIVEN
        $this->since = '2026-12-01';
        $unused = fn(CountedShape $list): array => array_map(static fn(FieldPath $one): string => $one->value, $this->advise(self::type(), $list)->unusedSearchable);

        // THEN
        self::assertSame(['title'], $unused($this->shape("title == 'a'", '', typical: 0.01)));
        self::assertSame([], $unused($this->shape("title contains 'a'", '', typical: 0.01)));

        // WHEN
        $this->saveProfile("title contains 'x'");

        // THEN
        self::assertSame([], $unused($this->shape("title == 'a'", '', typical: 0.01)));

        // WHEN
        $this->setUp();
        $this->since = '2026-12-22';

        // THEN
        self::assertSame([], $unused($this->shape("title == 'a'", '', typical: 0.01)));
    }

    #[TestWith(['2026-12-21 12:00:00', null, null, '2026-12-01', 2])]
    #[TestWith(['2026-12-21 12:00:01', null, null, '2026-12-01', 0])]
    #[TestWith(['2026-12-01', '2026-12-21 12:00:01', null, '2026-12-01', 0])]
    #[TestWith(['2026-12-01', null, '2026-12-21 12:00:01', '2026-12-01', 1])]
    #[TestWith(['2026-12-01', null, null, '2026-12-21 12:00:01', 1])]
    public function testNobodyUsedItIsSaidOnlyAfterThirtyDaysWithoutAGap(string $since, ?string $leftOut, ?string $lookupsChanged, string $versionCreated, int $kinds): void
    {
        // GIVEN
        $moment = static fn(?string $at): ?\DateTimeImmutable => $at === null ? null : new \DateTimeImmutable($at);
        $type = self::type('[{"equal": ["unit"], "sort": "year"}]', created: $versionCreated);
        $this->counts->shapes = new CountedShapes($moment($since), $moment($leftOut), $moment($lookupsChanged), $this->shape("name == 'a'", '', calls: 0));

        // WHEN
        $advice = new AdviseOnType($this->counts, $this->amounts, $this->profiles, new MockClock('2027-01-20 12:00:00'))($type);

        // THEN
        self::assertSame($kinds, (\count($advice->unusedLookups) > 0 ? 1 : 0) + ($advice->unusedFields !== [] ? 1 : 0));
        self::assertEquals(new \DateTimeImmutable('2026-12-21 12:00:00'), $this->counts->usedSince);
    }

    public function testATypeWhoseListsWereNeverCountedIsNotJudged(): void
    {
        // GIVEN
        $this->counts->shapes = new CountedShapes();

        // WHEN
        $advice = new AdviseOnType($this->counts, $this->amounts, $this->profiles, new MockClock('2028-01-01'))(self::type('[{"equal": ["unit"], "sort": "year"}]'));

        // THEN
        self::assertSame([0, [], null], [\count($advice->unusedLookups), $advice->unusedFields, $advice->toSend]);
    }

    /** What points at an object is looked for by the reference and the condition of a profile. */
    public function testALookupThatServesWhatIsNotCountedIsUsed(): void
    {
        // GIVEN
        $this->since = '2026-12-01';
        $type = self::type('[{"equal": ["owner", "status"]}]');
        $unused = $this->advise($type, $this->shape('unit == 1', '', typical: 0.01));
        $this->saveProfile("status == 'a'");

        // THEN
        self::assertCount(1, $unused->unusedLookups);
        self::assertCount(0, $this->advise($type, $this->shape('unit == 1', '', typical: 0.01))->unusedLookups);
    }

    /** Whatever is asked for, the store takes what is proposed. */
    public function testEveryProposalIsAccepted(): void
    {
        // GIVEN
        $conditions = ["status == 'a'", 'unit == 1', 'year == 2', "name == 'x'", "title == 'y'", "ends_on == '2027-01-01'", 'year > 1'];
        $shapes = [];

        for ($set = 1; $set < 2 ** \count($conditions); ++$set) {
            foreach (['', 'ends_on', '-name', 'year'] as $sort) {
                $shapes[] = $this->shape(implode(' and ', array_filter($conditions, static fn(int $bit): bool => ($set >> $bit & 1) === 1, \ARRAY_FILTER_USE_KEY)), $sort, calls: 20 + $set);
            }
        }

        foreach (array_chunk($shapes, 7) as $some) {
            $type = self::type('[{"equal": ["unit"], "sort": "year"}, {"equal": ["status"], "sort": "ends_on"}]');

            // WHEN
            $advice = $this->advise($type, ...$some);

            // THEN
            self::assertCount(\count($some), $advice->slow);

            if ($advice->toSend !== null) {
                self::assertCount(\count($advice->toSend), new TypeDefinitionParser()->parseLookups($type->definition, json_encode(LookupJson::all($advice->toSend), \JSON_THROW_ON_ERROR)));
            }
        }
    }

    private function advise(Type $type, CountedShape ...$shapes): TypeAdvice
    {
        $this->counts->shapes = new CountedShapes(new \DateTimeImmutable($this->since), null, null, ...$shapes);

        return new AdviseOnType($this->counts, $this->amounts, $this->profiles, new MockClock('2027-01-20 12:00:00'))($type);
    }

    private function shape(string $filter, string $sort, string $profile = '', int $calls = 100, float $typical = 0.5): CountedShape
    {
        $type = self::type();
        $fields = $type->definition->fields;
        $field = LocatedField::find($fields, ltrim($sort, '-'));
        $query = ObjectQuery::page(VisibleType::everything($type), $fields, $filter === '' ? null : FilterParser::parse($filter, $fields), new ObjectSort($field instanceof LocatedField ? $field : null, str_starts_with($sort, '-')), new PageSize(20), null);
        $shape = ListShape::of($query);

        if ($profile !== '') {
            $shape = new ListShape($shape->filter, ShapeReading::of(FilterParser::parse($profile, $fields)), $shape->sort, $shape->descending);
        }

        return new CountedShape($shape, $calls, $calls * $typical, 2 * $typical, $typical, new \DateTimeImmutable('2027-01-20'));
    }

    private function saveProfile(string $filter): void
    {
        $this->profiles->save(new AccessDocuments()->profile(json_encode(['description' => 'Reads.', 'types' => ['contract' => ['filter' => $filter, 'classifications' => ['public' => 'show']]]], \JSON_THROW_ON_ERROR))->named(new ProfileName('reader')));
    }

    /** @return list<string|null> */
    private static function proposed(TypeAdvice $advice): array
    {
        return array_map(static fn(SlowList $one): ?string => $one->advice->lookup === null ? null : self::inWords(LookupJson::one($one->advice->lookup)), $advice->slow);
    }

    /** @return list<array{string, string|null}> */
    private static function obstacles(TypeAdvice $advice): array
    {
        $found = [];

        foreach ($advice->slow as $slow) {
            if ($slow->advice->obstacle !== null) {
                $found[] = [$slow->advice->obstacle->value, $slow->advice->condition];
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function sent(TypeAdvice $advice): array
    {
        return $advice->toSend === null ? [] : array_map(self::inWords(...), LookupJson::all($advice->toSend)['lookups']);
    }

    /** @param array<string, string|list<string>> $lookup */
    private static function inWords(array $lookup): string
    {
        return implode(',', (array) ($lookup['equal'] ?? [])) . '|' . implode((array) ($lookup['sort'] ?? []));
    }

    private static function type(string $lookups = '[]', string $without = '', string $notFilterable = '', string $created = '2026-01-01', string $unique = '[]', string $notSearchable = ''): Type
    {
        $fields = [];

        foreach ([
            'unit' => ['kind' => 'integer'],
            'status' => ['kind' => 'choice', 'options' => ['a', 'b']],
            'ends_on' => ['kind' => 'date'],
            'year' => ['kind' => 'integer'],
            'code' => ['kind' => 'text', 'max_length' => 200],
            'name' => ['kind' => 'text', 'max_length' => 255],
            'title' => ['kind' => 'text', 'max_length' => 255, 'searchable' => $notSearchable !== 'title'],
        ] as $name => $more) {
            if ($name !== $without) {
                $fields[] = ['name' => $name, 'filterable' => $name !== $notFilterable] + $more;
            }
        }

        $fields[] = ['name' => 'owner', 'kind' => 'reference', 'to' => 'contract'];
        $fields[] = ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5, 'filterable' => true]];
        $fields[] = ['name' => 'payment', 'kind' => 'structure', 'fields' => [['name' => 'times', 'kind' => 'integer', 'filterable' => true, 'classification' => 'public', 'description' => 'One.']]];
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-000000000001'), new TypeDefinitionParser()->parse(json_encode([
            'name' => 'contract',
            'description' => 'A contract.',
            'fields' => array_map(static fn(array $field): array => $field + ['classification' => 'public', 'description' => 'One.'], $fields),
            'lookups' => json_decode($lookups, flags: \JSON_THROW_ON_ERROR),
            'unique' => json_decode($unique, flags: \JSON_THROW_ON_ERROR),
        ], \JSON_THROW_ON_ERROR)), new \DateTimeImmutable($created));
        $type->activate();

        return $type;
    }
}
