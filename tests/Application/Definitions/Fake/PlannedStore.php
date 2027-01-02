<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Fake;

use App\Application\Definitions\Apply\RunningMigration;
use App\Application\Definitions\Apply\StepsToDo;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\Apply\TriedMigration;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Port\RemoteStore;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\ProfileNames;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use App\Application\Migrations\FindingCounts;
use App\Application\Types\TypeNames;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;

/** Has a plan ready, and writes down what it was asked to do. */
final class PlannedStore implements RemoteStore, RemoteStores
{
    public const string MIGRATION = '0195c1a2-7b3e-7f10-9c44-000000000001';

    /** @var list<string> */
    public array $done = [];

    /** @var list<TriedMigration> what each dry run says, one that passes when there are no more */
    public array $tried = [];

    /** @var list<array{MigrationState, string|null}> what each look at a migration finds, and then that it is over */
    public array $looks = [];

    public ?SentFiles $files = null;

    private bool $isPlanned = false;

    /**
     * @param string $changed the name of what somebody else changes before its step
     * @param bool $comesBack whether the same is planned again when it was done
     */
    public function __construct(private readonly StorePlan $plan, private readonly string $changed = '', private readonly bool $comesBack = false) {}

    public static function with(StepToDo ...$steps): self
    {
        return new self(self::planned(new StepsToDo(...$steps)));
    }

    public static function inTheWay(DefinitionFinding ...$findings): self
    {
        return new self(self::planned(new StepsToDo(), new DefinitionFindings(...$findings)));
    }

    public static function planned(StepsToDo $steps, DefinitionFindings $findings = new DefinitionFindings()): StorePlan
    {
        return new StorePlan($steps, new TypeNames(new TypeName('unit')), new TypeNames(), new TypeNames(new TypeName('payroll')), new ProfileNames(new ProfileName('old')), $findings);
    }

    public function at(StoreAddress $address): RemoteStore
    {
        return $this;
    }

    public function definitions(): \Generator
    {
        throw new \LogicException('Nobody asked for the definitions.');
    }

    public function plan(SentFiles $files): StorePlan
    {
        $this->files = $files;

        $plan = $this->isPlanned && !$this->comesBack ? self::planned(new StepsToDo()) : $this->plan;
        $this->isPlanned = true;

        return $plan;
    }

    public function define(TypeName $name, DefinitionJson $definition): void
    {
        $this->note($name->value, $definition, '');
    }

    public function change(TypeName $name, DefinitionJson $definition, ExpectedVersion $expected): void
    {
        $this->note($name->value, $definition, $expected->value->toString());
    }

    public function tryMigration(TypeName $name, DefinitionJson $request, ExpectedVersion $expected): TriedMigration
    {
        $this->note('try ' . $name->value, $request, $expected->value->toString());

        return array_shift($this->tried) ?? new TriedMigration($name, 3, false, new FindingCounts(), new FindingCounts(), new ProfileNames());
    }

    public function migrate(TypeName $name, DefinitionJson $request, ExpectedVersion $expected): MigrationId
    {
        $this->note('migrate ' . $name->value, $request, $expected->value->toString());

        return new MigrationId(self::MIGRATION);
    }

    public function migration(TypeName $name, MigrationId $id): RunningMigration
    {
        [$state, $obstacle] = array_shift($this->looks) ?? [MigrationState::Switched, null];

        return new RunningMigration($name, $id, $state, 2, 3, $obstacle);
    }

    public function save(ProfileName $name, DefinitionJson $profile, ExpectedRevision $expected): void
    {
        $this->note($name->value, $profile, (string) $expected->value);
    }

    private function note(string $name, DefinitionJson $sent, string $expected): void
    {
        if ($name === $this->changed) {
            throw StoreHasChanged::before('PUT ' . $name);
        }

        $this->done[] = trim(\sprintf('%s %s %s', $name, $sent->text, $expected));
    }
}
