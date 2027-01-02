<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Definitions\Apply\ApplyPlan;
use App\Application\Definitions\Apply\DifferenceText;
use App\Application\Definitions\Apply\DifferenceTexts;
use App\Application\Definitions\Apply\MigrationToWaitFor;
use App\Application\Definitions\Apply\PlanDirectory;
use App\Application\Definitions\Apply\ProfileToSave;
use App\Application\Definitions\Apply\StepsToDo;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\TriedMigration;
use App\Application\Definitions\Apply\TryMigrations;
use App\Application\Definitions\Apply\TypeToChange;
use App\Application\Definitions\Apply\TypeToDefine;
use App\Application\Definitions\Apply\TypeToMigrate;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\ProfileNames;
use App\Application\Migrations\FindingCount;
use App\Application\Migrations\FindingCounts;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Infrastructure\Definitions\HttpRemoteStores;
use App\Tests\Application\Definitions\Fake\InMemoryDirectory;
use App\Tests\Application\Definitions\Fake\PlannedStore;
use App\UserInterface\Console\ApplyDefinitionsCommand;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ApplyDefinitionsCommandTest extends TestCase
{
    private const string PLAN = <<<'TEXT'
        define the type supplier
        change the type unit, which is at 1.3
          the field "<info>" is new
          profiles that open nothing of it afterwards, or show more: auditor
        create the profile staff
        replace the profile clerk
        The store keeps its lookups of: unit
        Types without a file, which stay: payroll
        Profiles without a file, which stay: old
        Steps: 4

        TEXT;

    public function testItShowsThePlanAndDoesItStepByStep(): void
    {
        // GIVEN
        $store = PlannedStore::with(...self::steps());

        // WHEN
        $ran = self::apply($store, yes: true);

        // THEN
        self::assertSame([0, self::PLAN . <<<'TEXT'
            now: define the type supplier
            now: change the type unit, which is at 1.3
            now: create the profile staff
            now: replace the profile clerk
            Done.

            TEXT], $ran);
        self::assertSame(['supplier {"a":1}', 'unit {"a":2} 1.3', 'staff {"a":3} 0', 'clerk {"a":4} 7'], $store->done);
    }

    #[TestWith([true, true, ''])]
    #[TestWith([false, false, "Nothing was done.\n"])]
    public function testItChangesNothingWithoutAWordThatItMay(bool $check, bool $yes, string $said): void
    {
        // GIVEN
        $store = PlannedStore::with(...self::steps());

        // WHEN
        [$status, $text] = self::apply($store, $check, $yes);

        // THEN
        self::assertSame([1, self::PLAN . $said], [$status, $text]);
        self::assertSame([], $store->done);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNothingToDoIsASuccess(bool $check): void
    {
        [$status, $text] = self::apply(PlannedStore::with(), $check);

        self::assertSame(0, $status);
        self::assertStringEndsWith("There is nothing to do.\n", $text);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFindingStopsEverything(bool $check): void
    {
        // GIVEN
        $finding = new DefinitionFinding(DefinitionPath::of(new TypeName('unit')), new MappingError(JsonPointer::fromString('/fields/1/to'), 'definition.unknown_type', 'There is no type <b>.', null));

        // WHEN
        [$status, $text] = self::apply(PlannedStore::inTheWay($finding), $check, yes: true);

        // THEN
        self::assertSame(2, $status);
        self::assertStringEndsWith("types/unit.json /fields/1/to: There is no type <b>.\nThis is in the way, and nothing can be done.\n", $text);
    }

    /** What was done before stays, and nothing after it is tried. */
    public function testItEndsWhereSomebodyElseWasFaster(): void
    {
        // GIVEN
        $store = new PlannedStore(PlannedStore::planned(new StepsToDo(...self::steps())), changed: 'unit');

        // WHEN
        [$status, $text] = self::apply($store, yes: true);

        // THEN
        self::assertSame(2, $status);
        self::assertStringEndsWith("now: change the type unit, which is at 1.3\nPUT unit: somebody else has changed it since the plan was made, and this step was not done. Start again, and read the new plan.\n", $text);
        self::assertSame(['supplier {"a":1}'], $store->done);
    }

    public function testWhatComesBackAfterItWasDoneIsNoSuccess(): void
    {
        // GIVEN
        $store = new PlannedStore(PlannedStore::planned(new StepsToDo(...self::steps())), comesBack: true);

        // WHEN
        [$status, $text] = self::apply($store, yes: true);

        // THEN
        self::assertSame([2, 4], [$status, \count($store->done)]);
        self::assertStringEndsWith("app:types:check says what is wrong with them.\n" . self::PLAN, $text);
    }

    public function testAMigrationIsTriedAndWaitedFor(): void
    {
        // GIVEN
        $store = PlannedStore::with(...self::migrating());
        $store->looks = [[MigrationState::Waiting, null], [MigrationState::Waiting, null], [MigrationState::Copying, null], [MigrationState::Copying, 'It broke off.'], [MigrationState::Copying, 'It broke off.'], [MigrationState::Switched, null]];

        // WHEN
        [$status, $text] = self::apply($store, yes: true, migrate: true);

        // THEN
        self::assertSame(0, $status, $text);
        self::assertSame(['unit {"a":1} 1.0', 'try unit {"m":1} 1.1', 'migrate unit {"m":1} 1.1', 'try unit {"m":2} 2.0', 'migrate unit {"m":2} 2.0', 'staff {"a":3} 0'], $store->done);
        self::assertStringContainsString(<<<'TEXT'
            migrate the type unit, which is at 1.1, with migrations/unit/02-b.json
              the field "b" is new
              profiles that open nothing of it afterwards, or show more: staff
            migrate the type unit, which is at 2.0

            TEXT, $text);
        self::assertStringContainsString(<<<'TEXT'
            now: migrate the type unit, which is at 1.1, with migrations/unit/02-b.json
              tried with 3 objects of unit: all pass
              waiting for app:migrations:run of the store, 2 of 3 objects
              copying, 2 of 3 objects
              copying, 2 of 3 objects. The last run got no further: It broke off.
              switched, 2 of 3 objects
            now: migrate the type unit, which is at 2.0

            TEXT, $text);
    }

    public function testItStopsBeforeAMigrationNobodyAllowed(): void
    {
        // GIVEN
        $store = PlannedStore::with(...self::migrating());

        // WHEN
        [$status, $text] = self::apply($store, yes: true);

        // THEN
        self::assertSame([1, ['unit {"a":1} 1.0']], [$status, $store->done]);
        self::assertStringEndsWith("Stopped before this, which keeps everybody from writing the type until it is over: migrate the type unit, which is at 1.1, with migrations/unit/02-b.json. With --with-migrations it is done.\n", $text);
    }

    public function testAMigrationThatRunsIsWaitedForWithoutBeingAllowed(): void
    {
        // GIVEN
        $store = PlannedStore::with(new MigrationToWaitFor(new TypeName('unit'), new MigrationId(PlannedStore::MIGRATION)));

        // THEN
        self::assertSame(0, self::apply($store, yes: true)[0]);
    }

    #[TestWith([MigrationState::Blocked, 'blocked: 2 objects do not pass.'])]
    #[TestWith([MigrationState::Abandoned, 'abandoned.'])]
    public function testAMigrationThatStopsEndsTheCommand(MigrationState $state, string $said): void
    {
        // GIVEN
        $store = PlannedStore::with(...self::migrating());
        $store->looks = [[MigrationState::Copying, null], [$state, $state === MigrationState::Blocked ? '2 objects do not pass.' : null]];

        // WHEN
        [$status, $text] = self::apply($store, yes: true, migrate: true);

        // THEN
        self::assertSame([2, 3], [$status, \count($store->done)]);
        self::assertStringEndsWith(\sprintf("The migration %s of the type unit is %s\n", PlannedStore::MIGRATION, $said), $text);
    }

    /** @param list<string> $closed */
    #[TestWith([2, 0, [], "it cannot be done\n  object.too_large of b: 2 objects\n"])]
    #[TestWith([0, 1, [], "it cannot be done\n  b loses its value: 1 objects\n"])]
    #[TestWith([0, 0, ['auditor'], "it cannot be done\n  the profile auditor has no file, and would open nothing of it any more\n"])]
    #[TestWith([0, 0, ['staff'], "all pass\n"])]
    public function testAMigrationThatDoesNotPassIsNotStarted(int $failing, int $emptied, array $closed, string $said): void
    {
        // GIVEN
        $tried = new TriedMigration(
            new TypeName('unit'),
            10_000,
            true,
            new FindingCounts(...$failing === 0 ? [] : [new FindingCount('b', 'object.too_large', $failing)]),
            new FindingCounts(...$emptied === 0 ? [] : [new FindingCount('b', '', $emptied)]),
            new ProfileNames(...array_map(static fn(string $name): ProfileName => new ProfileName($name), $closed)),
        );
        [$applied, $checked] = [PlannedStore::with(...self::migrating()), PlannedStore::with(...self::migrating())];
        $applied->tried = $checked->tried = [$tried];
        $passes = $closed === ['staff'];

        // WHEN
        [$status, $text] = self::apply($applied, yes: true, migrate: true);
        $check = self::apply($checked, check: true);

        // THEN
        self::assertSame([$passes ? 0 : 2, $passes], [$status, \in_array('migrate unit {"m":1} 1.1', $applied->done, true)]);
        self::assertStringContainsString('tried with 10000 objects of unit, and there are more: ' . $said, $text);
        self::assertSame($passes ? 1 : 2, $check[0]);
        self::assertSame(['try unit {"m":1} 1.1'], $checked->done);
        self::assertStringContainsString($said, $check[1]);
        self::assertStringEndsWith("Not tried, because other steps come first: migrate the type unit, which is at 2.0\n", $check[1]);
    }

    /** A pipeline would take 1 for a change that can be made. */
    public function testAStoreThatDoesNotAnswerIsInTheWay(): void
    {
        self::assertSame(2, self::apply(new HttpRemoteStores(''), check: true, address: 'http://127.0.0.1:1')[0]);
        self::assertSame(2, self::apply(PlannedStore::with(), check: true, address: '')[0]);
    }

    /** @return list<StepToDo> */
    private static function steps(): array
    {
        return [
            new TypeToDefine(new TypeName('supplier'), new DefinitionJson('{"a":1}')),
            new TypeToChange(new TypeName('unit'), ExpectedVersion::parse('1.3'), new DifferenceTexts(new DifferenceText('the field "<info>" is new')), new ProfileNames(new ProfileName('auditor')), new DefinitionJson('{"a":2}')),
            new ProfileToSave(new ProfileName('staff'), new ExpectedRevision(0), new DefinitionJson('{"a":3}')),
            new ProfileToSave(new ProfileName('clerk'), new ExpectedRevision(7), new DefinitionJson('{"a":4}')),
        ];
    }

    /** @return list<StepToDo> */
    private static function migrating(): array
    {
        $migration = static fn(string $version, ?DefinitionPath $with, bool $canBeTried, string $request, string ...$differences): TypeToMigrate => new TypeToMigrate(
            new TypeName('unit'),
            ExpectedVersion::parse($version),
            $with,
            new DifferenceTexts(...array_map(static fn(string $one): DifferenceText => new DifferenceText($one), $differences)),
            $differences === [] ? new ProfileNames() : new ProfileNames(new ProfileName('staff')),
            new ProfileNames(new ProfileName('staff')),
            $canBeTried,
            new DefinitionJson($request),
        );

        return [
            new TypeToChange(new TypeName('unit'), ExpectedVersion::parse('1.0'), new DifferenceTexts(), new ProfileNames(), new DefinitionJson('{"a":1}')),
            $migration('1.1', DefinitionPath::migration('unit', '02-b'), true, '{"m":1}', 'the field "b" is new'),
            $migration('2.0', null, false, '{"m":2}'),
            new ProfileToSave(new ProfileName('staff'), new ExpectedRevision(0), new DefinitionJson('{"a":3}')),
        ];
    }

    /** @return array{int, string} */
    private static function apply(RemoteStores $stores, bool $check = false, bool $yes = false, string $address = 'https://store', bool $migrate = false): array
    {
        $output = new BufferedOutput();
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $command = new ApplyDefinitionsCommand(new PlanDirectory($stores, new InMemoryDirectory(['types/unit.json' => '{}'])), new ApplyPlan($stores), new TryMigrations($stores), 0);

        return [$command(new SymfonyStyle($input, $output), '/definitions', $address, $check, $yes, $migrate), $output->fetch()];
    }
}
