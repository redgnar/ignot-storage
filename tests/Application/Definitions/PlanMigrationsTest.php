<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinitionsPlan;
use App\Application\Definitions\MigrateTypeStep;
use App\Application\Migrations\Formula\FormulaParser;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class PlanMigrationsTest extends PlanTestCase
{
    private const string RENAME = '{"rename": {"from": "%s", "to": "%s"}}';

    /**
     * The unit has gone from "a" by way of "b" to "c", and "note" was added in place in between.
     *
     * @param list<string> $expected
     */
    #[DataProvider('stores')]
    public function testAStoreGoesOnFromWhereItIs(int $versions, array $expected): void
    {
        // GIVEN
        $this->storeAfter($versions, self::way());

        // WHEN
        $plan = $this->plan(['unit' => self::unit('c', 'note')], migrations: ['unit' => self::way()]);

        // THEN
        self::assertSame([$expected, []], [self::steps($plan), self::rest($plan)[4]]);
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function stores(): iterable
    {
        yield 'two migrations behind' => [1, ['migrate unit 1.0 with 02-b', 'change unit 2.0 with 3-note: the field "note" is new', 'migrate unit 2.1 with 10-c, later']];
        yield 'one migration behind' => [2, ['change unit 2.0 with 3-note: the field "note" is new', 'migrate unit 2.1 with 10-c, later']];
        yield 'right before a migration' => [3, ['migrate unit 2.1 with 10-c']];
        yield 'everything is done' => [4, []];
    }

    public function testAStoreThatWasMadeOfTheLastDefinitionNeedsNoFile(): void
    {
        // GIVEN
        $this->store(self::unit('c', 'note', 'later'));

        // THEN
        self::assertSame([], self::steps($this->plan(['unit' => self::unit('c', 'note', 'later')], migrations: ['unit' => self::way()])));
        self::assertSame(['define area'], self::steps($this->plan(['area' => str_replace('"unit"', '"area"', self::unit('c'))], migrations: ['area' => ['1' => str_replace('"unit"', '"area"', self::unit('a'))]])));
    }

    /** What came in place since is left to the last file. */
    public function testATypeThatNeverWasWhatAFileSaysTakesTheOneThatFits(): void
    {
        // GIVEN
        $this->store(self::unit('b', 'more'));

        // WHEN
        $plan = $this->plan(['unit' => self::unit('c', 'more', 'end')], migrations: ['unit' => ['1' => self::unit('a'), '2' => self::migration(self::unit('b'), 'a', 'b'), '3' => self::migration(self::unit('c', 'more'), 'b', 'c')]]);

        // THEN
        self::assertSame(['migrate unit 1.0 with 3', 'change unit 2.0: the field "end" is new'], self::steps($plan));
    }

    /** No check misses a step that only fills a field nobody has yet. */
    public function testAPersonDecidesWhenSeveralFilesFit(): void
    {
        // GIVEN
        $this->store(self::unit('a'));
        $files = [
            '1' => self::unit('a', 'note'),
            '2' => \sprintf('{"definition": %s, "steps": [{"set": {"field": "sum", "value": "old.a"}}]}', self::unit('a', 'note', 'sum')),
            '3' => self::migration(self::unit('b', 'note', 'sum'), 'a', 'b'),
        ];

        // WHEN
        $plan = $this->plan(['unit' => self::unit('b', 'note', 'sum')], migrations: ['unit' => $files]);

        // THEN
        self::assertSame([[], ['migrations/unit/2.json  definition.several_fit', 'migrations/unit/3.json  definition.several_fit']], [self::steps($plan), self::rest($plan)[4]]);
    }

    /** @param list<string> $expected */
    #[TestWith([2, ['migrate unit 2.0 with 3', 'migrate unit 3.0 with 4, later']])]
    #[TestWith([3, ['migrate unit 3.0 with 4']])]
    #[TestWith([4, []])]
    public function testAMigrationThatTakesAnotherBackComesAfterIt(int $versions, array $expected): void
    {
        // GIVEN
        $way = ['1' => self::unit('a'), '2' => self::migration(self::unit('b'), 'a', 'b'), '3' => self::migration(self::unit('a'), 'b', 'a'), '4' => self::migration(self::unit('c'), 'a', 'c')];
        $this->storeAfter($versions, $way);

        // THEN
        self::assertSame($expected, self::steps($this->plan(['unit' => self::unit('c')], migrations: ['unit' => $way])));
    }

    /** @param list<string> $expected */
    #[TestWith([2, ['migrate unit 2.0 with 3', 'migrate unit 3.0 with 4, later']])]
    #[TestWith([4, []])]
    public function testADefinitionThatComesTwiceIsDoneOnceForEachFile(int $versions, array $expected): void
    {
        // GIVEN
        $way = [1 => self::unit('a'), 2 => self::migration(self::unit('b'), 'a', 'b'), 3 => self::migration(self::unit('a'), 'b', 'a'), 4 => self::migration(self::unit('b'), 'a', 'b')];
        $this->storeAfter($versions, $way);

        // THEN
        self::assertSame($expected, self::steps($this->plan(['unit' => self::unit('b')], migrations: ['unit' => $way])));
    }

    /** Two of them would fit, and the one that is done says which it is. */
    public function testLookupsOfTheStoreDoNotHideWhichFileIsDone(): void
    {
        // GIVEN
        $this->store(substr(self::numbers('a', 'note'), 0, -1) . ', "lookups": [{"equal": ["a"], "sort": "note"}]}');
        $files = [
            '1' => self::numbers('a', 'note'),
            '2' => \sprintf('{"definition": %s, "steps": [{"set": {"field": "sum", "value": "old.a"}}]}', self::numbers('a', 'note', 'sum')),
            '3' => self::migration(self::numbers('b', 'note', 'sum'), 'a', 'b'),
        ];

        // THEN
        self::assertSame(['migrate unit 1.0 with 2, with the lookups a note', 'migrate unit 2.0 with 3, later, with the lookups b note'], self::steps($this->plan(['unit' => self::numbers('b', 'note', 'sum')], migrations: ['unit' => $files])));
    }

    /**
     * @param list<string> $done what the store went through
     * @param array<int, string> $files
     * @param array{list<string>, list<string>} $expected the steps and the findings
     */
    #[DataProvider('raises')]
    public function testStepsAreDoneOnceForEachFile(array $done, array $files, array $expected): void
    {
        // GIVEN
        $this->storeAfter(\count($done), $done);

        // THEN
        self::assertSame($expected, self::outcome($this->plan(['unit' => self::described('end')], migrations: ['unit' => $files])));
    }

    /** @return iterable<string, array{list<string>, array<int, string>, array{list<string>, list<string>}}> */
    public static function raises(): iterable
    {
        $start = self::described('start');
        $changed = ['migrations/unit/2.json  definition.migration_changed'];

        yield 'the definition of a used file was changed' => [[$start, self::raise('once')], [1 => $start, 2 => self::raise('end')], [[], $changed]];
        yield 'and the first file is gone' => [[$start, self::raise('once')], [2 => self::raise('end')], [[], $changed]];
        yield 'and the type was changed in place since' => [[$start, self::raise('once'), self::described('later')], [1 => $start, 2 => self::raise('end')], [[], $changed]];
        yield 'its steps were changed too, so nobody can tell' => [[$start, self::raise('once')], [1 => $start, 2 => self::raise('end', 3)], [['migrate unit 2.0 with 2'], []]];
        yield 'its steps alone were changed' => [[$start, self::raise('end')], [1 => $start, 2 => self::raise('end', 3)], [[], []]];
        yield 'a second time' => [[$start, self::raise('once')], [1 => $start, 2 => self::raise('once'), 3 => self::raise('end')], [['migrate unit 2.0 with 3'], []]];
        yield 'both times are done' => [[$start, self::raise('once'), self::raise('end')], [1 => $start, 2 => self::raise('once'), 3 => self::raise('end')], [[], []]];
        yield 'a second time after the first file went' => [[$start, self::raise('once')], [3 => self::raise('end')], [[], ['migrations/unit/3.json  definition.migration_changed']]];
    }

    /** @param list<string> $expected */
    #[TestWith([false, ['migrations/unit/3.json  definition.migration_skipped']])]
    #[TestWith([true, []])]
    public function testAFileBetweenTwoThatAreDoneIsNotPassedOverInSilence(bool $jumpedByHand, array $expected): void
    {
        // GIVEN
        $way = [1 => self::unit('a'), 2 => self::migration(self::unit('b'), 'a', 'b'), 4 => self::migration(self::unit('c'), 'b', 'c')];
        $this->storeAfter(3, $jumpedByHand ? [$way[1], $way[2], self::replacing(self::unit('c'), 'b')] : $way);
        $between = self::replacing(self::unit('b', 'sum'), 'b');

        // THEN
        self::assertSame([[], $expected], self::outcome($this->plan(['unit' => self::unit('c')], migrations: ['unit' => $way + [3 => $between]])));
    }

    public function testAMigrationThatRunsAlreadyIsNotStartedAgainForAChangedFile(): void
    {
        // GIVEN
        $this->running(self::raise('once'), self::described('start'));

        // THEN
        self::assertSame([[], ['migrations/unit/1.json  definition.migration_changed']], self::outcome($this->plan(['unit' => self::described('end')], migrations: ['unit' => [1 => self::raise('end')]])));
    }

    public function testWhatWasAbandonedIsStillToDo(): void
    {
        // GIVEN
        $this->store(self::described('start'));
        $this->over(TypeVersion::first(), self::read(self::raise('end')))->abandon(new \DateTimeImmutable());

        // THEN
        self::assertSame([['migrate unit 1.0 with 2'], []], self::outcome($this->plan(['unit' => self::described('end')], migrations: ['unit' => [1 => self::described('start'), 2 => self::raise('end')]])));
    }

    public function testWithoutAFileThatFitsTheDifferencesAreNamed(): void
    {
        // GIVEN
        $this->store(self::unit('x'));

        // WHEN
        $plan = $this->plan(['unit' => self::unit('c', 'note')], migrations: ['unit' => self::way()]);

        // THEN
        self::assertSame([[], ['types/unit.json /fields definition.needs_migration']], [self::steps($plan), self::rest($plan)[4]]);
    }

    public function testAFileWhoseTurnItIsHasToFit(): void
    {
        // GIVEN
        $this->store(self::unit('a'));
        $type = $this->types->find(new TypeName('unit')) ?? self::fail('It was stored.');
        $type->change(new TypeDefinitionParser()->parse(self::unit('a', 'by_hand')), new \DateTimeImmutable());
        $this->types->save($type);

        // THEN
        self::assertSame(['migrations/unit/02-b.json /definition/fields migration.step_missing'], self::rest($this->plan(['unit' => self::unit('c', 'note')], migrations: ['unit' => self::way()]))[4]);
    }

    /** @param list<string> $expected */
    #[TestWith(['"audited": true', ['migrate unit 1.0: "audited" is switched']])]
    #[TestWith(['"audited": true, "description": "y"', ['migrate unit 1.0: "description" is another, "audited" is switched']])]
    public function testWhatNeedsNoStepNeedsNoFile(string $more, array $expected): void
    {
        // GIVEN
        $this->store(self::unit('a'));

        // THEN
        self::assertSame($expected, self::steps($this->plan(['unit' => json_encode((array) json_decode('{' . $more . '}') + (array) json_decode(self::unit('a')), \JSON_THROW_ON_ERROR)])));
    }

    /** One of the three cannot serve any more, because its field goes. */
    public function testLookupsGoAlongUnderTheNewNames(): void
    {
        // GIVEN
        $lookups = ', "lookups": [{"equal": ["a"], "sort": "size"}, {"equal": ["size", "a"]}, {"equal": ["old"], "sort": "a"}]}';
        $this->store(substr(self::numbers('a', 'size', 'old'), 0, -1) . $lookups);
        $file = \sprintf('{"definition": %s, "steps": [%s, {"remove": {"field": "old"}}]}', self::numbers('b', 'size'), \sprintf(self::RENAME, 'a', 'b'));

        // WHEN
        $plan = $this->plan(['unit' => self::numbers('b', 'size')], migrations: ['unit' => ['1' => $file]]);

        // THEN
        self::assertSame(['migrate unit 1.0 with 1, with the lookups b size, size b'], self::steps($plan));
        self::assertSame([['unit'], ['unit']], \array_slice(self::rest($plan), 0, 2));
    }

    public function testAFileThatDecidesAboutLookupsIsObeyed(): void
    {
        // GIVEN
        $this->store(substr(self::numbers('a', 'size'), 0, -1) . ', "lookups": [{"equal": ["a"], "sort": "size"}]}');
        $none = static fn(string $definition): string => substr($definition, 0, -1) . ', "lookups": []}';

        // THEN
        self::assertSame(['migrate unit 1.0 with 1'], self::steps($this->plan(['unit' => $none(self::numbers('b', 'size'))], migrations: ['unit' => ['1' => self::migration($none(self::numbers('b', 'size')), 'a', 'b')]])));
    }

    /** The profile is saved as it is, because it was written for the field that had another name. */
    public function testProfilesAreJudgedByWhatTheTypesWillBeAndSavedLast(): void
    {
        // GIVEN
        $this->store(self::unit('a'));
        $this->store(str_replace('"unit"', '"area"', self::unit('a')));
        $this->profile('staff', '{"description": "x", "types": {"unit": {"fields": {"a": "show"}}}}');

        // WHEN
        $plan = $this->plan(
            ['unit' => self::unit('b'), 'area' => str_replace('"unit"', '"area"', self::unit('a', 'note')), 'work' => self::type('work', self::reference('unit', 'unit'))],
            ['staff' => '{"description": "x", "types": {"unit": {"fields": {"b": "show"}}}}'],
            ['unit' => ['1' => self::migration(self::unit('b'), 'a', 'b')]],
        );

        // THEN
        self::assertSame(['define work', 'change area 1.0: the field "note" is new', 'migrate unit 1.0 with 1; staff', 'save staff'], self::steps($plan));
    }

    public function testAMigrationThatPointsAtANewTypeIsTriedLater(): void
    {
        // GIVEN
        $this->store(self::unit('a'));
        $unit = self::type('unit', self::text('b'), self::reference('area', 'area'));

        // THEN
        self::assertSame(
            ['define area', 'migrate unit 1.0 with 1, later'],
            self::steps($this->plan(['unit' => $unit, 'area' => self::type('area', self::text('name'))], migrations: ['unit' => ['1' => self::migration($unit, 'a', 'b')]])),
        );
    }

    public function testAMigrationThatRunsIsWaitedFor(): void
    {
        // GIVEN
        $this->running(self::migration(self::unit('b'), 'a', 'b'));

        // THEN
        self::assertSame(
            ['wait for unit', 'change unit 2.0 with 3-note: the field "note" is new', 'migrate unit 2.1 with 10-c, later'],
            self::steps($this->plan(['unit' => self::unit('c', 'note')], migrations: ['unit' => self::way()])),
        );
    }

    public function testAMigrationThatIsBlockedIsInTheWay(): void
    {
        // GIVEN
        $migration = $this->running(self::migration(self::unit('b'), 'a', 'b'));
        $migration->begin(1, WatchedChanges::none());
        $migration->reject(1);
        $migration->finishCopying();

        // THEN
        self::assertSame([[], ['types/unit.json  definition.migration_blocked']], self::outcome($this->plan(['unit' => self::unit('b')], migrations: ['unit' => self::way()])));
    }

    public function testEveryFileIsReadLikeARequest(): void
    {
        // GIVEN
        $this->store(self::unit('a'));
        $right = self::migration(self::unit('b'), 'a', 'b');

        // WHEN
        $plan = $this->plan(['unit' => self::unit('b')], migrations: ['unit' => [
            'first' => $right,
            '1' => str_replace('"steps"', '"stepz"', $right),
            '2' => str_replace('"unit"', '"area"', $right),
            '3' => '{"dry_run": true, ' . substr($right, 1),
            '4' => str_replace('"unit"', '"area"', self::unit('a')),
            '5' => '{"name": "unit"}',
            '06-a' => $right,
            '6-b' => $right,
        ], 'ghost' => ['1' => str_replace('"unit"', '"ghost"', $right)], 'Unit' => ['1' => $right]]);

        // THEN
        self::assertSame([
            'migrations/unit/first.json  definition.file_name',
            'migrations/unit/1.json /steps schema.required',
            'migrations/unit/1.json /stepz schema.additionalProperties',
            'migrations/unit/2.json /definition/name definition.other_name',
            'migrations/unit/3.json /dry_run definition.dry_run',
            'migrations/unit/4.json /name definition.other_name',
            'migrations/unit/5.json /description schema.required',
            'migrations/unit/5.json /fields schema.required',
            'migrations/unit/6-b.json  definition.same_number',
            'migrations/Unit/1.json  definition.file_name',
            'migrations/ghost/1.json  definition.type_missing',
        ], self::rest($plan)[4]);
    }

    /** What is sent instead of the file has the steps of the file, and the store takes it. */
    public function testWhatIsSentIsAMigrationFromWhatTheStoreHas(): void
    {
        // GIVEN
        $this->store(substr(self::numbers('a', 'size'), 0, -1) . ', "lookups": [{"equal": ["a"], "sort": "size"}]}');
        $stored = $this->types->find(new TypeName('unit')) ?? self::fail('It was stored.');

        // WHEN
        $plan = $this->plan(['unit' => self::numbers('b', 'size')], migrations: ['unit' => ['1' => self::migration(self::numbers('b', 'size'), 'a', 'b')]]);

        // THEN
        $step = iterator_to_array($plan->steps)[0] ?? null;
        self::assertInstanceOf(MigrateTypeStep::class, $step);
        self::assertFalse($step->isTheFile);
        self::assertSame('b', MigrationPlan::of($stored->definition, $step->request, new FormulaParser())->succession()->of(new FieldPath('a'))?->value);
    }

    /** @return array<string, string> in no order, and "10" comes after "3" */
    private static function way(): array
    {
        return [
            '10-c' => self::migration(self::unit('c', 'note'), 'b', 'c'),
            '01-a' => self::unit('a'),
            '3-note' => self::unit('b', 'note'),
            '02-b' => self::migration(self::unit('b'), 'a', 'b'),
        ];
    }

    private static function migration(string $definition, string $from, string $to): string
    {
        return \sprintf('{"definition": %s, "steps": [%s]}', $definition, \sprintf(self::RENAME, $from, $to));
    }

    /** A definition whose highest number is another, so that a step can change the numbers. */
    private static function described(string $which): string
    {
        return str_replace('"filterable": true', '"filterable": true, "max": ' . ['start' => 9, 'once' => 8, 'later' => 10, 'end' => 7][$which], self::numbers('a'));
    }

    private static function raise(string $which, int $factor = 2): string
    {
        return \sprintf('{"definition": %s, "steps": [{"set": {"field": "a", "value": "old.a * %d"}}]}', self::described($which), $factor);
    }

    /** All other fields of the definition are filled from the one that goes or stays. */
    private static function replacing(string $definition, string $former): string
    {
        $fields = array_filter(iterator_to_array(new TypeDefinitionParser()->parse($definition)->fields), static fn(Field $field): bool => $field->name->value !== $former);
        $steps = array_map(static fn(Field $field): array => ['set' => ['field' => $field->name->value, 'value' => 'old.' . $former]], array_values($fields));

        return \sprintf('{"definition": %s, "steps": %s}', $definition, json_encode(str_contains($definition, \sprintf('"%s"', $former)) ? $steps : [...$steps, ['remove' => ['field' => $former]]], \JSON_THROW_ON_ERROR));
    }

    private static function unit(string ...$fields): string
    {
        return self::type('unit', ...array_map(static fn(string $name): string => self::text($name), $fields));
    }

    private static function numbers(string ...$fields): string
    {
        return self::type('unit', ...array_map(static fn(string $name): string => \sprintf('{"kind": "integer", "name": "%s", "classification": "x", "description": "x", "filterable": true}', $name), $fields));
    }

    /**
     * A store that has done so many of the files.
     *
     * @param array<array-key, string> $way
     */
    private function storeAfter(int $files, array $way): void
    {
        ksort($way, \SORT_NATURAL);

        foreach (\array_slice(array_values($way), 0, $files) as $index => $file) {
            if ($index === 0) {
                $this->store($file);

                continue;
            }

            $type = $this->types->find(new TypeName('unit')) ?? self::fail('It was stored.');

            if (str_contains($file, '"steps"')) {
                $request = self::read($file);
                $migration = $this->over($type->version, $request);
                $migration->begin(0, WatchedChanges::none());
                $migration->finishCopying();
                $migration->switchOver(new \DateTimeImmutable());
                $type->migrateTo($request->definition, MigrationPlan::of($type->definition, $request, new FormulaParser())->succession(), new \DateTimeImmutable());
            } else {
                $type->change(new TypeDefinitionParser()->parse($file), new \DateTimeImmutable());
            }

            $this->types->save($type);
        }
    }

    private function over(TypeVersion $from, MigrationRequest $request): Migration
    {
        $migration = Migration::of(new MigrationId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', \count($this->over))), new TypeName('unit'), $from, new \DateTimeImmutable());
        $this->over = [[$migration, $request], ...$this->over];

        return $migration;
    }

    private function running(string $request, ?string $start = null): Migration
    {
        $id = new MigrationId('0195c1a2-7b3e-7f10-9c44-0000000000aa');
        $this->store($start ?? self::unit('a'), static fn(Type $type) => $type->beginMigration($id));
        $this->running = [Migration::of($id, new TypeName('unit'), TypeVersion::first(), new \DateTimeImmutable()), self::read($request)];

        return $this->running[0];
    }

    private static function read(string $request): MigrationRequest
    {
        return new MigrationDocuments(new TypeDefinitionParser())->parse($request);
    }

    /** @return array{list<string>, list<string>} */
    private static function outcome(DefinitionsPlan $plan): array
    {
        return [self::steps($plan), self::rest($plan)[4]];
    }
}
