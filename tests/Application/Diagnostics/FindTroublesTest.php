<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics;

use App\Application\Diagnostics\CommandRun;
use App\Application\Diagnostics\FindTroubles;
use App\Application\Diagnostics\StoreCommand;
use App\Application\Diagnostics\Trouble;
use App\Application\Files\TypesWithFiles;
use App\Application\Types\ActiveTypes;
use App\Application\Types\GetType;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeVersion;
use App\Tests\Application\Diagnostics\Fake\FixedAmounts;
use App\Tests\Application\Diagnostics\Fake\KeptRuns;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class FindTroublesTest extends TestCase
{
    private const string NOW = '2027-01-20 12:00:00';

    private KeptRuns $runs;

    private FixedAmounts $amounts;

    protected function setUp(): void
    {
        $this->runs = new KeptRuns();
        $this->amounts = new FixedAmounts();

        foreach (StoreCommand::cases() as $command) {
            $this->runs->keep($command, new CommandRun(new \DateTimeImmutable(self::NOW), false));
        }
    }

    public function testNothingIsFoundWhenEverythingRan(): void
    {
        self::assertSame([], $this->find(self::type()));
    }

    #[TestWith([StoreCommand::RefreshTables, '2 days'])]
    #[TestWith([StoreCommand::CheckTypes, '2 days'])]
    #[TestWith([StoreCommand::CheckFiles, '2 days'])]
    #[TestWith([StoreCommand::PurgeFiles, '1 hour'])]
    #[TestWith([StoreCommand::MeasureUpkeep, '10 minutes'])]
    public function testACommandMayPauseForSoLong(StoreCommand $command, string $pause): void
    {
        // GIVEN
        $limit = new \DateTimeImmutable(self::NOW)->modify('-' . $pause);

        // WHEN
        $this->runs->keep($command, new CommandRun($limit, false));
        $within = $this->find(self::type());
        $this->runs->keep($command, new CommandRun($limit->modify('-1 second'), false));
        $beyond = $this->find(self::type());

        // THEN
        self::assertSame([], $within);
        self::assertSame(['command_does_not_run ' . $command->value], $beyond);
    }

    public function testACommandThatNeverRanIsMissedOnlyWhenSomebodyNeedsIt(): void
    {
        // GIVEN
        $this->runs->runs = [];

        // THEN
        self::assertSame([], $this->find());
        self::assertSame([], $this->find(self::type(created: '2027-01-20 11:30:00')));
        self::assertSame(['command_does_not_run app:tables:refresh', 'command_does_not_run app:types:check'], $this->find(self::type(files: false)));
        self::assertCount(4, $this->find(self::type()));
    }

    public function testEndedTokensThatWaitAreCounted(): void
    {
        // GIVEN
        unset($this->runs->runs['app:access-tokens:purge']);
        $this->amounts->tokens = [new \DateTimeImmutable('2027-01-18 12:00:00')];
        $fresh = $this->find(self::type());
        $this->amounts->tokens[] = new \DateTimeImmutable('2027-01-18 11:59:59');

        // THEN
        self::assertSame([], $fresh);
        self::assertSame(['command_does_not_run app:access-tokens:purge 1'], $this->find(self::type()));
    }

    public function testACommandThatFailedIsSaid(): void
    {
        // GIVEN
        $this->runs->keep(StoreCommand::CheckTypes, new CommandRun(new \DateTimeImmutable(self::NOW), true));

        // THEN
        self::assertSame(['command_failed app:types:check'], $this->find(self::type()));
    }

    public function testAMigrationThatWaitsNeedsItsCommand(): void
    {
        // GIVEN
        $type = self::type();
        $migration = self::migration($type, '2027-01-20 11:49:59');
        $this->runs->keep(StoreCommand::RunMigrations, new CommandRun(new \DateTimeImmutable('2027-01-20 11:00:00'), false));

        // THEN
        self::assertSame(['command_does_not_run app:migrations:run 1'], $this->find($type, $migration));
        self::assertSame([], $this->find($type, self::migration($type, '2027-01-20 11:50:00')));
        self::assertSame([], $this->find($type));
    }

    public function testAMigrationThatGetsNoFurtherIsSaidOnce(): void
    {
        // GIVEN
        $type = self::type();
        $blocked = self::migration($type, '2027-01-19 10:00:00');
        $blocked->begin(1, WatchedChanges::none());
        $blocked->finishCopying();
        $blocked->block('There are objects that do not pass.');
        $this->runs->keep(StoreCommand::RunMigrations, new CommandRun(new \DateTimeImmutable(self::NOW), true));

        // THEN
        self::assertSame(['migration_blocked'], $this->find($type, $blocked));
        self::assertSame(['migration_breaks_off'], $this->find($type, self::migration($type, '2027-01-19 10:00:00', 'It broke.')));
        self::assertSame(['command_failed app:migrations:run'], $this->find($type, self::migration($type, '2027-01-19 10:00:00')));
    }

    /** @return list<string> */
    private function find(?Type $type = null, ?Migration $migration = null): array
    {
        $types = new InMemoryTypes();
        $migrations = self::createStub(MigrationRepository::class);
        $migrations->method('open')->willReturn($migration === null || !$migration->isOpen(new \DateTimeImmutable(self::NOW)) ? new Migrations() : new Migrations($migration));
        $migrations->method('find')->willReturn($migration);

        if ($type !== null) {
            $type = clone $type;

            if ($migration !== null) {
                $type->beginMigration($migration->id);
            }

            $types->save($type);
        }

        $active = new ActiveTypes(new InMemoryCatalogue($type === null ? [] : ['contract']), new GetType($types));
        $troubles = new FindTroubles($this->runs, $this->amounts, new TypesWithFiles($active), $migrations, new MockClock(self::NOW))($type === null ? [] : [$type]);

        return array_map(static fn(Trouble $one): string => $one->kind->value . ($one->command === null ? '' : ' ' . $one->command->value) . ($one->waiting === 0 ? '' : ' ' . $one->waiting), $troubles);
    }

    private static function type(string $created = '2027-01-01', bool $files = true): Type
    {
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-000000000001'), new TypeDefinitionParser()->parse(\sprintf('{"name": "contract", "description": "A contract.", "fields": [{"name": "scan", "kind": "%s", "classification": "public", "description": "A scan."}]}', $files ? 'file' : 'integer')), new \DateTimeImmutable($created));
        $type->activate();

        return $type;
    }

    private static function migration(Type $type, string $sent, ?string $trouble = null): Migration
    {
        $new = Migration::of(new MigrationId('0195c1a2-7b3e-7f10-9c44-000000000002'), $type->definition->name, TypeVersion::first(), new \DateTimeImmutable($sent));

        return new Migration($new->id, $new->type, $new->from, $new->created, $new->state, null, 0, 0, $new->emptied, null, $new->watched, null, null, true, $trouble);
    }
}
