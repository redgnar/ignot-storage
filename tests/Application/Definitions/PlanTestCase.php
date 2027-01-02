<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Access\AffectedProfile;
use App\Application\Access\AffectedProfiles;
use App\Application\Access\FindAffectedProfiles;
use App\Application\Definitions\ChangeTypeStep;
use App\Application\Definitions\DefinedNames;
use App\Application\Definitions\DefineTypeStep;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionsPlan;
use App\Application\Definitions\Document\DefinitionsDocuments;
use App\Application\Definitions\FindRoute;
use App\Application\Definitions\MigrateTypeStep;
use App\Application\Definitions\OrderTypes;
use App\Application\Definitions\PlanDefinitions;
use App\Application\Definitions\PlanStep;
use App\Application\Definitions\ReadFile;
use App\Application\Definitions\ReadFiles;
use App\Application\Definitions\SaveProfileStep;
use App\Application\Definitions\WaitForMigrationStep;
use App\Application\Migrations\Formula\FormulaParser;
use App\Application\Objects\LocatedField;
use App\Application\Types\Port\TablesInspector;
use App\Application\Types\TablesFinding;
use App\Application\Types\TablesFindings;
use App\Application\Types\TablesProblem;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\Migrations;
use App\Domain\Objects\Signature;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\UserInterface\Http\Definitions\DifferenceWords;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

abstract class PlanTestCase extends TestCase
{
    protected InMemoryTypes $types;

    protected InMemoryProfiles $profiles;

    /** @var list<string> */
    protected array $names = [];

    /** @var list<string> types whose tables are not what they should be */
    protected array $broken = [];

    /** @var array{Migration, MigrationRequest}|null */
    protected ?array $running = null;

    /** @var list<array{Migration, MigrationRequest}> those of the type unit that were switched or abandoned, the newest first */
    protected array $over = [];

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->profiles = new InMemoryProfiles(new InMemoryTokens());
    }

    /** @param (callable(Type): void)|null $then */
    protected function store(string $definition, ?callable $then = null, bool $active = true): void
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

    protected function profile(string $name, string $document): void
    {
        $this->profiles->save(new AccessDocuments()->profile($document)->named(new ProfileName($name)), new Signature(null, new \DateTimeImmutable()));
    }

    /**
     * @param array<string, string> $types
     * @param array<string, string> $profiles
     * @param array<string, array<array-key, string>> $migrations by the types and the names of the files
     */
    protected function plan(array $types, array $profiles = [], array $migrations = []): DefinitionsPlan
    {
        $objects = new InMemoryObjects();

        foreach ($this->names as $name) {
            $objects->know($this->types->find(new TypeName($name)) ?? self::fail('It was stored.'));
        }

        $tables = self::createStub(TablesInspector::class);
        $tables->method('together')->willReturnSelf();
        $tables->method('inspect')->willReturnCallback(fn(TypeName $name): TablesFindings => \in_array($name->value, $this->broken, true) ? new TablesFindings(new TablesFinding(TablesProblem::Missing, 'an index')) : new TablesFindings());
        $repository = self::createStub(MigrationRepository::class);
        $repository->method('ofType')->willReturnCallback(fn(Type $type): Migrations => new Migrations(...$type->definition->name->value === 'unit' ? array_column($this->over, 0) : []));
        $repository->method('find')->willReturnCallback(fn(): ?Migration => $this->running[0] ?? null);
        $repository->method('requestOf')->willReturnCallback(fn(Migration $one): MigrationRequest => array_find([...$this->over, ...array_filter([$this->running])], static fn(array $known): bool => $known[0] === $one)[1] ?? throw new \LogicException('There is no such migration.'));
        $clock = new MockClock();
        sort($this->names);

        return new PlanDefinitions(
            new DefinedNames(new InMemoryCatalogue($this->names), $this->profiles),
            $this->types,
            $objects,
            $tables,
            $repository,
            $this->profiles,
            new ReadFiles($this->types, new ReadFile(new TypeDefinitionParser(), new AccessDocuments(), new MigrationDocuments(new TypeDefinitionParser()))),
            new FindRoute($this->types, $repository, new FormulaParser(), new FindAffectedProfiles($this->profiles), $clock),
            new OrderTypes($this->types, $objects, new FindAffectedProfiles($this->profiles), $clock),
        )(new DefinitionsDocuments()->parse(\sprintf('{"types": {%s}, "profiles": {%s}, "migrations": {%s}}', self::members($types), self::members($profiles), self::members(array_map(static fn(array $files): string => '{' . self::members($files) . '}', $migrations)))));
    }

    /** @param array<array-key, string> $files */
    protected static function members(array $files): string
    {
        return implode(',', array_map(static fn(string $name, string $text): string => \sprintf('"%s": %s', $name, $text), array_keys($files), $files));
    }

    /** @return list<string> */
    protected static function steps(DefinitionsPlan $plan): array
    {
        return array_map(static function (PlanStep $step): string {
            if ($step instanceof SaveProfileStep) {
                return \sprintf('save %s%s', $step->name->value, $step->revision->value === 0 ? ', new' : '');
            }

            if ($step instanceof DefineTypeStep) {
                return \sprintf('define %s%s', $step->definition->name->value, $step->isTheFile ? '' : ' with ' . implode(' ', array_map(static fn(LocatedField $one): string => $one->path(), iterator_to_array(LocatedField::all($step->definition->fields), false))));
            }

            if ($step instanceof WaitForMigrationStep) {
                return \sprintf('wait for %s', $step->migration->type->value);
            }

            if ($step instanceof MigrateTypeStep) {
                return \sprintf(
                    'migrate %s %s%s%s%s%s%s',
                    $step->request->definition->name->value,
                    $step->version->toString(),
                    $step->with === null ? '' : ' with ' . $step->with->file(),
                    $step->canBeTried ? '' : ', later',
                    self::lookups($step->isTheFile, $step->request->definition),
                    $step->with === null ? ': ' . self::differences($step->differences) : '',
                    self::affected($step->profiles),
                );
            }

            self::assertInstanceOf(ChangeTypeStep::class, $step);

            return \sprintf('change %s %s%s: %s%s%s', $step->definition->name->value, $step->version->toString(), $step->with === null ? '' : ' with ' . $step->with->file(), self::differences($step->differences), self::lookups($step->isTheFile, $step->definition), self::affected($step->profiles));
        }, iterator_to_array($plan->steps, false));
    }

    private static function differences(Differences $differences): string
    {
        return implode(', ', array_map(DifferenceWords::of(...), iterator_to_array($differences, false)));
    }

    private static function lookups(bool $isTheFile, TypeDefinition $definition): string
    {
        return $isTheFile ? '' : ', with the lookups ' . implode(', ', array_map(static fn(Lookup $one): string => implode(' ', array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($one->fields()))), iterator_to_array($definition->lookups)));
    }

    private static function affected(AffectedProfiles $profiles): string
    {
        return implode('', array_map(static fn(AffectedProfile $one): string => '; ' . $one->name->value, iterator_to_array($profiles, false)));
    }

    /** @return array{list<string>, list<string>, list<string>, list<string>, list<string>} */
    protected static function rest(DefinitionsPlan $plan): array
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

    protected static function type(string $name, string ...$fields): string
    {
        return \sprintf('{"name": "%s", "description": "x", "fields": [%s]}', $name, implode(', ', $fields));
    }

    protected static function text(string $name, string $more = ''): string
    {
        return \sprintf('{"kind": "text", "name": "%s", "classification": "x", "description": "x"%s}', $name, $more === '' ? '' : ', ' . $more);
    }

    protected static function reference(string $name, string $to, bool $required = false): string
    {
        return \sprintf('{"kind": "reference", "name": "%s", "to": "%s", "classification": "x", "description": "x", "required": %s}', $name, $to, $required ? 'true' : 'false');
    }
}
