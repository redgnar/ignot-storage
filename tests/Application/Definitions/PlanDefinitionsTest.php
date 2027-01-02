<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Access\AffectedProfile;
use App\Application\Access\FindAffectedProfiles;
use App\Application\Definitions\ChangeTypeStep;
use App\Application\Definitions\DefinedNames;
use App\Application\Definitions\DefineTypeStep;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\DefinitionsPlan;
use App\Application\Definitions\Document\DefinitionsDocuments;
use App\Application\Definitions\OrderTypes;
use App\Application\Definitions\PlanDefinitions;
use App\Application\Definitions\PlanStep;
use App\Application\Definitions\ReadFiles;
use App\Application\Definitions\SaveProfileStep;
use App\Application\Objects\LocatedField;
use App\Application\Types\Port\TablesInspector;
use App\Application\Types\TablesFinding;
use App\Application\Types\TablesFindings;
use App\Application\Types\TablesProblem;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\UserInterface\Http\Definitions\DifferenceWords;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PlanDefinitionsTest extends TestCase
{
    private InMemoryTypes $types;

    private InMemoryProfiles $profiles;

    /** @var list<string> */
    private array $names = [];

    /** @var list<string> types whose tables are not what they should be */
    private array $broken = [];

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->profiles = new InMemoryProfiles(new InMemoryTokens());
    }

    public function testNewTypesComeAfterThoseTheyPointAt(): void
    {
        // WHEN
        $plan = $this->plan([
            'a' => self::type('a', self::reference('b', 'b', true), self::reference('itself', 'a')),
            'b' => self::type('b', '{"kind": "list", "name": "all", "classification": "x", "description": "x", "of": {"kind": "reference", "to": "c"}}'),
            'c' => self::type('c', self::text('name')),
        ], ['staff' => '{"description": "x", "types": {"a": {}}}']);

        // THEN
        self::assertSame(['define c', 'define b', 'define a', 'save staff, new'], self::steps($plan));
        self::assertSame([[], [], [], [], []], self::rest($plan));
    }

    public function testWhatTheStoreHasAlreadyIsNotDoneAgain(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name')));
        $this->store(self::type('payroll', self::text('name')));
        $this->profile('staff', '{"description": "x", "types": {"unit": {"classifications": {"x": "show", "y": "hide"}}}}');
        $this->profile('other', '{"description": "x", "types": {"unit": {}}}');

        // WHEN
        $plan = $this->plan(['unit' => self::type('unit', self::text('name'))], ['staff' => '{"types": {"unit": {"classifications": {"y": "hide", "x": "show"}}}, "parameters": [], "description": "x"}']);

        // THEN
        self::assertSame([], self::steps($plan));
        self::assertSame([[], [], ['payroll'], ['other'], []], self::rest($plan));
    }

    public function testAChangeSaysWhatItChanges(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name'), self::text('note')));
        $this->profile('staff', '{"description": "x", "types": {"unit": {"classifications": {"x": "show"}}}}');

        // WHEN
        $plan = $this->plan(['unit' => self::type('unit', self::text('note'), self::text('name'), self::reference('area', 'area')), 'area' => self::type('area', self::text('name'))]);

        // THEN
        self::assertSame(['define area', 'change unit 1.0: the field "area" is new, the order of "fields" is another; staff'], self::steps($plan));
    }

    /** The order of the fields stays, or adding them again would be a change of its own. */
    public function testACircleIsOpenedWhereAFieldCanBeAddedLater(): void
    {
        // WHEN
        $plan = $this->plan([
            'a' => self::type('a', self::text('name'), self::reference('b', 'b', true)),
            'b' => self::type('b', self::text('name'), self::reference('c', 'c'), self::reference('a', 'a')),
            'c' => self::type('c', self::text('name'), self::reference('a', 'a'), self::text('end')),
            'd' => self::type('d', self::reference('a', 'a', true)),
        ]);

        // THEN
        self::assertSame([
            'define b with name', 'define a', 'define c', 'define d', 'change b 1.0: the field "c" is new, the field "a" is new',
        ], self::steps($plan));
    }

    /**
     * @param list<string> $fields
     * @param list<string> $expected
     */
    #[TestWith([['{"kind": "structure", "name": "part", "classification": "x", "description": "x", "required": true, "fields": [%s, %s]}'], ['define a with part.name', 'define b', 'change a 1.0: the field "part.b" is new']])]
    #[TestWith([['{"kind": "structure", "name": "part", "classification": "x", "description": "x", "fields": [%2$s]}', '%1$s'], ['define a with name', 'define b', 'change a 1.0: the field "part" is new']])]
    #[TestWith([['{"kind": "list", "name": "part", "classification": "x", "description": "x", "required": true, "of": {"kind": "structure", "fields": [%s, %s]}}'], ['define a with part.name', 'define b', 'change a 1.0: the field "part.b" is new']])]
    #[TestWith([['{"kind": "list", "name": "part", "classification": "x", "description": "x", "of": {"kind": "reference", "to": "b"}}', '%1$s'], ['define a with name', 'define b', 'change a 1.0: the field "part" is new']])]
    #[TestWith([['{"kind": "structure", "name": "part", "classification": "x", "description": "x", "fields": [%1$s, {"kind": "reference", "name": "b", "to": "b", "classification": "x", "description": "x", "required": true}]}', '%1$s'], ['define a with name', 'define b', 'change a 1.0: the field "part" is new']])]
    #[TestWith([['{"kind": "text", "name": "name", "max_length": 5, "filterable": true, "classification": "x", "description": "x"}', '%2$s'], ['define a with name', 'define b', 'change a 1.0: the field "b" is new, "unique" is another'], '"unique": [["name", "b"]]'])]
    public function testTheSmallestPartWaits(array $fields, array $expected, string $more = ''): void
    {
        // WHEN
        $plan = $this->plan([
            'a' => substr(self::type('a', ...array_map(static fn(string $field): string => \sprintf($field, self::text('name'), self::reference('b', 'b')), $fields)), 0, -1) . ($more === '' ? '}' : ", $more}"),
            'b' => self::type('b', self::reference('a', 'a', true)),
        ]);

        // THEN
        self::assertSame($expected, self::steps($plan));
    }

    public function testACircleOfRequiredFieldsIsNamedAtEachOfThem(): void
    {
        // WHEN
        $plan = $this->plan([
            'a' => self::type('a', self::text('name'), self::reference('b', 'b', true)),
            'b' => self::type('b', '{"kind": "structure", "name": "part", "classification": "x", "description": "x", "required": true, "fields": [' . self::reference('a', 'a', true) . ']}'),
            'c' => self::type('c', self::reference('b', 'b')),
            'd' => self::type('d', self::text('name')),
        ]);

        // THEN
        self::assertSame([], self::steps($plan));
        self::assertSame(['types/a.json /fields/1 definition.circle', 'types/b.json /fields/0/fields/0 definition.circle'], self::rest($plan)[4]);
    }

    /**
     * @param list<string> $kept
     * @param list<string> $lost
     * @param list<string> $steps
     */
    #[TestWith(['', ['kept'], [], ['change unit 1.0: "description" is another, with the lookups name size']])]
    #[TestWith([', "lookups": []', [], [], ['change unit 1.0: "description" is another, "lookups" is another']])]
    #[TestWith([', "lookups": [{"equal": ["size"], "sort": "name"}]', [], [], ['change unit 1.0: "description" is another, "lookups" is another']])]
    public function testLookupsStayUnlessTheFileHasSome(string $ofFile, array $kept, array $lost, array $steps): void
    {
        // GIVEN
        $fields = [self::text('name', '"max_length": 20, "filterable": true'), '{"kind": "integer", "name": "size", "classification": "x", "description": "x", "filterable": true}'];
        $this->store(substr(self::type('unit', ...$fields), 0, -1) . ', "lookups": [{"equal": ["name"], "sort": "size"}]}');

        // WHEN
        $plan = $this->plan(['unit' => str_replace('"description": "x", "fields"', '"description": "y", "fields"', substr(self::type('unit', ...$fields), 0, -1)) . $ofFile . '}']);

        // THEN
        self::assertSame($steps, self::steps($plan));
        self::assertSame([$kept === [] ? [] : ['unit'], $lost], \array_slice(self::rest($plan), 0, 2));
    }

    public function testALookupWhoseFieldCannotServeItIsLost(): void
    {
        // GIVEN
        $size = '{"kind": "integer", "name": "size", "classification": "x", "description": "x", "filterable": true}';
        $rank = str_replace('"size"', '"rank"', $size);
        $this->store(substr(self::type('unit', $size, $rank, str_replace('"size"', '"year"', $size)), 0, -1) . ', "lookups": [{"equal": ["size"], "sort": "rank"}, {"equal": ["year"], "sort": "rank"}]}');

        // WHEN
        $plan = $this->plan(['unit' => self::type('unit', str_replace('"filterable": true', '"filterable": false', $size), $rank, str_replace('"size"', '"year"', $size))]);

        // THEN
        self::assertSame(['change unit 1.0: "filterable" of the field "size" is switched, "lookups" is another, with the lookups year rank'], self::steps($plan));
        self::assertSame([['unit'], ['unit']], \array_slice(self::rest($plan), 0, 2));
    }

    public function testEverythingWrongIsNamedAtOnce(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name')));

        // WHEN
        $plan = $this->plan([
            'Unit' => self::type('unit', self::text('name')),
            'area' => self::type('region', self::text('name')),
            'half' => '{"name": "half", "description": "x", "fields": []}',
            'job' => self::type('job', self::reference('half', 'half'), self::reference('area', 'area'), self::reference('ghost', 'ghost')),
            'unit' => self::type('unit', self::text('title'), self::text('name', '"required": true')),
        ], [
            'A' => '{"description": "x", "types": {"unit": {}}}',
            'auditor' => '{"description": "x", "parameters": ["area"], "types": {"unit": {"fields": {"title": "show", "size": "show"}}, "half": {"fields": {"size": "show"}}, "ghost": {}}}',
            'staff' => '{"description": "x", "types": {}}',
        ]);

        // THEN
        self::assertSame([], self::steps($plan));
        self::assertSame([
            'types/Unit.json  definition.file_name',
            'types/area.json /name definition.other_name',
            'types/half.json /fields schema.minItems',
            'profiles/A.json  definition.file_name',
            'profiles/staff.json /types schema.minProperties',
            'types/job.json /fields/2/to definition.unknown_type',
            'types/unit.json /fields/1/required definition.needs_migration',
            'profiles/auditor.json /types/unit/fields/size profile.unknown_field',
            'profiles/auditor.json /types/ghost profile.unknown_type',
        ], self::rest($plan)[4]);
    }

    public function testAFileIsNoLargerThanWhatCanBeSent(): void
    {
        // GIVEN
        $type = self::type('unit', self::text('name'));
        $profile = '{"description":"x","types":{"unit":{}}}';
        $type = json_encode(json_decode($type), \JSON_THROW_ON_ERROR);
        $padded = static fn(string $json, int $bytes): string => str_replace('"description":"x","', '"description":"' . str_repeat('x', $bytes - \strlen($json) + 1) . '","', $json);

        // THEN
        $findings = fn(int $more): array => self::rest($this->plan(['unit' => $padded($type, TypeDefinitionParser::MAX_BYTES + $more)], ['staff' => $padded($profile, AccessDocuments::MAX_PROFILE_BYTES + $more)]))[4];
        self::assertSame(['types/unit.json /description schema.maxLength', 'profiles/staff.json /description schema.maxLength'], $findings(0));
        self::assertSame(['types/unit.json  definition.too_large', 'profiles/staff.json  definition.too_large'], $findings(1));
    }

    public function testAFileWithVeryManyFindingsShowsTheFirst(): void
    {
        // GIVEN
        $wrong = implode(',', array_map(static fn(int $number): string => \sprintf('"m%d": 1', $number), range(1, 200)));

        // THEN
        self::assertCount(2 * DefinitionFindings::MAX_OF_A_FILE, self::rest($this->plan(['a' => "{{$wrong}}", 'b' => "{{$wrong}}"]))[4]);
    }

    public function testATypeThatIsBeingMigratedIsWaitedFor(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name')), static fn(Type $type) => $type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-0000000000aa')));

        // THEN
        self::assertSame(['types/unit.json  definition.migrating'], self::rest($this->plan(['unit' => self::type('unit', self::text('name'), self::text('note'))]))[4]);
    }

    public function testADefinitionNobodyFinishedIsDefinedAgain(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name')), null, false);

        // THEN
        self::assertSame(['define unit'], self::steps($this->plan(['unit' => self::type('unit', self::text('title'))])));
    }

    public function testAChangeThatBrokeOffAfterTheDefinitionWasSavedIsSentAgain(): void
    {
        // GIVEN
        $this->store(self::type('area', self::text('name')));
        $this->store(self::type('unit', self::text('name')));
        $this->broken = ['unit'];

        // THEN
        self::assertSame(['change unit 1.0: '], self::steps($this->plan(['area' => self::type('area', self::text('name')), 'unit' => self::type('unit', self::text('name'))])));
    }

    /** It was written for the field that had the name before. */
    public function testAProfileThatOpensNothingAnyMoreIsSavedAgainAsItIs(): void
    {
        // GIVEN
        $this->store(self::type('unit', self::text('name')));
        $this->profile('staff', $profile = '{"description": "x", "types": {"unit": {"fields": {"name": "show"}}}}');
        $type = $this->types->find(new TypeName('unit'));
        self::assertNotNull($type);
        $type->migrateTo($type->definition, new FieldSuccession(), new \DateTimeImmutable());
        self::assertSame([], self::steps($this->plan([], ['staff' => $profile])));

        // WHEN
        $type->migrateTo(new TypeDefinitionParser()->parse(self::type('unit', self::text('title'))), new FieldSuccession(), new \DateTimeImmutable());
        $type->migrateTo(new TypeDefinitionParser()->parse(self::type('unit', self::text('name'))), new FieldSuccession(), new \DateTimeImmutable());
        $this->types->save($type);

        // THEN
        self::assertSame(['save staff'], self::steps($this->plan([], ['staff' => $profile])));
    }

    /** @param (callable(Type): void)|null $then */
    private function store(string $definition, ?callable $then = null, bool $active = true): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse($definition), new \DateTimeImmutable());

        if ($active) {
            $type->activate();
        }

        if ($then !== null) {
            $then($type);
        }

        $this->types->save($type);
        $this->names[] = $type->definition->name->value;
    }

    private function profile(string $name, string $document): void
    {
        $this->profiles->save(new AccessDocuments()->profile($document)->named(new ProfileName($name)));
    }

    /**
     * @param array<string, string> $types
     * @param array<string, string> $profiles
     */
    private function plan(array $types, array $profiles = []): DefinitionsPlan
    {
        $objects = new InMemoryObjects();

        foreach ($this->names as $name) {
            $objects->know($this->types->find(new TypeName($name)) ?? self::fail('It was stored.'));
        }

        $tables = self::createStub(TablesInspector::class);
        $tables->method('inspect')->willReturnCallback(fn(TypeName $name): TablesFindings => \in_array($name->value, $this->broken, true) ? new TablesFindings(new TablesFinding(TablesProblem::Missing, 'an index')) : new TablesFindings());
        $migrations = self::createStub(MigrationRepository::class);
        $migrations->method('ofType')->willReturn(new Migrations());
        $clock = new MockClock();
        sort($this->names);

        return new PlanDefinitions(
            new DefinedNames(new InMemoryCatalogue($this->names), $this->profiles),
            $this->types,
            $objects,
            $tables,
            $migrations,
            $this->profiles,
            new ReadFiles($this->types, new TypeDefinitionParser(), new AccessDocuments()),
            new OrderTypes($this->types, $objects, new FindAffectedProfiles($this->profiles), $clock),
            $clock,
        )(new DefinitionsDocuments()->parse(\sprintf('{"types": {%s}, "profiles": {%s}}', self::members($types), self::members($profiles))));
    }

    /** @param array<string, string> $files */
    private static function members(array $files): string
    {
        return implode(',', array_map(static fn(string $name, string $text): string => \sprintf('"%s": %s', $name, $text), array_keys($files), $files));
    }

    /** @return list<string> */
    private static function steps(DefinitionsPlan $plan): array
    {
        return array_map(static function (PlanStep $step): string {
            if ($step instanceof SaveProfileStep) {
                return \sprintf('save %s%s', $step->name->value, $step->revision->value === 0 ? ', new' : '');
            }

            if ($step instanceof DefineTypeStep) {
                return \sprintf('define %s%s', $step->definition->name->value, $step->isTheFile ? '' : ' with ' . implode(' ', array_map(static fn(LocatedField $one): string => $one->path(), iterator_to_array(LocatedField::all($step->definition->fields), false))));
            }

            self::assertInstanceOf(ChangeTypeStep::class, $step);

            $more = $step->isTheFile ? '' : ', with the lookups ' . implode(', ', array_map(static fn(Lookup $one): string => implode(' ', array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($one->fields()))), iterator_to_array($step->definition->lookups)));
            $profiles = array_map(static fn(AffectedProfile $one): string => '; ' . $one->name->value, iterator_to_array($step->profiles));

            return \sprintf('change %s %s: %s%s%s', $step->definition->name->value, $step->version->toString(), implode(', ', array_map(DifferenceWords::of(...), iterator_to_array($step->differences, false))), $more, implode('', $profiles));
        }, iterator_to_array($plan->steps, false));
    }

    /** @return array{list<string>, list<string>, list<string>, list<string>, list<string>} */
    private static function rest(DefinitionsPlan $plan): array
    {
        $types = static fn(TypeNames $names): array => array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($names, false));

        return [
            $types($plan->keptLookups),
            $types($plan->lostLookups),
            $types($plan->onlyTypes),
            array_map(static fn(ProfileName $name): string => $name->value, iterator_to_array($plan->onlyProfiles, false)),
            array_map(static fn(DefinitionFinding $one): string => \sprintf('%s %s %s', $one->file->value, $one->error->pointer->toString(), $one->error->code), iterator_to_array($plan->findings, false)),
        ];
    }

    private static function type(string $name, string ...$fields): string
    {
        return \sprintf('{"name": "%s", "description": "x", "fields": [%s]}', $name, implode(', ', $fields));
    }

    private static function text(string $name, string $more = ''): string
    {
        return \sprintf('{"kind": "text", "name": "%s", "classification": "x", "description": "x"%s}', $name, $more === '' ? '' : ', ' . $more);
    }

    private static function reference(string $name, string $to, bool $required = false): string
    {
        return \sprintf('{"kind": "reference", "name": "%s", "to": "%s", "classification": "x", "description": "x", "required": %s}', $name, $to, $required ? 'true' : 'false');
    }
}
