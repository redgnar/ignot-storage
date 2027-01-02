<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Objects\ObjectChanges;
use App\Application\Objects\Port\ChangeReader;
use App\Application\PageSize;
use App\Application\Types\ChangeType;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\GetType;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\ReferencedTypes;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\FreeLock;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Application\Types\Fake\RememberedChanges;
use App\Tests\Application\Types\Fake\StepByStep;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class ChangeTypeTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    private StepByStep $steps;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->steps = new StepByStep();
        $this->know(self::parse([self::field(['name' => 'a'])]));
    }

    public function testATypeIsSavedOnlyWhenItsTablesAreReady(): void
    {
        // GIVEN
        $new = self::parse([self::field(['name' => 'a']), self::field(['name' => 'b'])]);

        // WHEN
        $this->change($new);

        // THEN
        self::assertSame(['prepare 1 to 2 since 7', 'build 2', 'switch 2', 'finish 2', 'drop 2'], $this->steps->steps);
        self::assertTrue($this->type()->definition->equals($new));
        self::assertSame('1.1', $this->type()->version->toString());
        self::assertSame('2026-12-31', $this->type()->versionCreatedAt->format('Y-m-d'));
        self::assertCount(1, $this->types->definitionIn($this->type(), TypeVersion::first())->fields);
    }

    #[TestWith(['prepare', '1.0'])]
    #[TestWith(['build', '1.0'])]
    #[TestWith(['switch', '1.1'])]
    #[TestWith(['finish', '1.1'])]
    #[TestWith(['drop', '1.1'])]
    public function testWhateverStepBreaksOffRepeatingItFinishes(string $step, string $between): void
    {
        // GIVEN
        $new = self::parse([self::field(['name' => 'a']), self::field(['name' => 'b'])]);
        $this->steps->breaksAfter = $step;

        try {
            $this->change($new);
            self::fail('Nothing interrupted it.');
        } catch (\RuntimeException) {
        }

        $version = $this->type()->version->toString();
        $this->steps = new StepByStep();

        // WHEN
        $this->change($new);

        // THEN
        self::assertSame($between, $version);
        self::assertSame('1.1', $this->type()->version->toString());
        self::assertSame(['finish 2', 'drop 2'], \array_slice($this->steps->steps, -2));
        self::assertCount($between === '1.0' ? 5 : 4, $this->steps->steps);
    }

    public function testTheSameDefinitionChangesNothing(): void
    {
        // WHEN
        $this->change($this->type()->definition);

        // THEN
        self::assertSame('1.0', $this->type()->version->toString());
        self::assertSame(['prepare 1 to 1 since 7', 'build 1', 'finish 1', 'drop 1'], $this->steps->steps);
    }

    public function testOneDifferenceThatNeedsAMigrationRefusesAll(): void
    {
        // GIVEN
        $before = $this->type()->definition;

        // WHEN
        try {
            $this->change(self::parse([self::field(['name' => 'a', 'max_length' => 5, 'required' => true]), self::field(['name' => 'b'])]));
            self::fail('It was accepted.');
        } catch (TypeNeedsMigration $refusal) {
        }

        // THEN
        self::assertSame(['/fields/0/required', '/fields/0/max_length'], self::pointers($refusal->findings->errors));
        self::assertSame([[], '1.0'], [$this->steps->steps, $this->type()->version->toString()]);
        self::assertTrue($this->type()->definition->equals($before));
    }

    public function testATypeThatIsPointedAtHasToExist(): void
    {
        // WHEN
        try {
            $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'b', 'kind' => 'reference', 'to' => 'nothing'])]));
            self::fail('It was accepted.');
        } catch (DefinitionNotValid $refusal) {
        }

        // THEN
        self::assertSame(['/fields/1/to'], self::pointers($refusal->findings->errors));
        self::assertSame([], $this->steps->steps);
    }

    public function testAFieldCannotHaveTheNameOfATypeWhoseObjectsAreShownThere(): void
    {
        // GIVEN
        $points = static fn(string $name, string $rule): string => self::document(['name' => $name, 'fields' => [self::field(['name' => 'owner', 'kind' => 'reference', 'to' => 'customer', 'on_delete' => $rule, 'required' => $rule === 'cascade'])]]);
        $this->know(new TypeDefinitionParser()->parse($points('note', 'cascade')));
        $this->know(new TypeDefinitionParser()->parse($points('letter', 'refuse')));

        // WHEN
        $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'letter'])]));

        try {
            $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'letter']), self::field(['name' => 'note'])]));
            self::fail('It was accepted.');
        } catch (DefinitionNotValid $refusal) {
        }

        // THEN
        self::assertSame(['/fields/2/name'], self::pointers($refusal->findings->errors));
        self::assertSame('definition.name_taken', $refusal->findings->errors[0]->code);
        self::assertSame('1.1', $this->type()->version->toString());
    }

    public function testNothingIsTouchedWhenObjectsShareAValue(): void
    {
        // GIVEN
        $before = $this->type()->definition;
        $this->steps->shared = 'before';

        // WHEN
        try {
            $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'b'])]));
            self::fail('It was accepted.');
        } catch (ValuesShared) {
        }

        // THEN
        self::assertSame([], $this->steps->steps);
        self::assertTrue($this->type()->definition->equals($before));
    }

    public function testIndexesThatWereBuiltGoWhenAValueCameToBeShared(): void
    {
        // GIVEN
        $before = $this->type()->definition;
        $this->steps->shared = 'meanwhile';

        // WHEN
        try {
            $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'b'])]));
            self::fail('It was accepted.');
        } catch (ValuesShared) {
        }

        // THEN
        self::assertSame(['prepare 1 to 2 since 7', 'build 2', 'drop 1', 'prepare 1 to 1 since 7', 'build 1'], $this->steps->steps);
        self::assertTrue($this->type()->definition->equals($before));
    }

    public function testATypeThatIsNotThereIsRefused(): void
    {
        // THEN
        $this->expectException(TypeNotFound::class);

        // WHEN
        $this->change($this->type()->definition, 'nothing');
    }

    /** Both had seen the same version, and one of them waited for the other. */
    public function testWhoeverWaitedForAnotherChangeIsToldOfIt(): void
    {
        // GIVEN
        $lock = new class (fn() => $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'b'])]))) implements DefinitionLock {
            /** @param \Closure(): void $meanwhile */
            public function __construct(private \Closure $meanwhile) {}

            public function hold(callable $work): void
            {
                $work();
            }

            public function holdForLong(callable $work): void
            {
                ($this->meanwhile)();
                $work();
            }
        };

        // WHEN
        try {
            $this->change(self::parse([self::field(['name' => 'a']), self::field(['name' => 'c'])]), lock: $lock, expected: ExpectedVersion::parse('1.0'));
            self::fail('It wrote over the change of somebody else.');
        } catch (UnexpectedVersion) {
        }

        // THEN
        self::assertSame(['a', 'b'], array_map(static fn(Field $field): string => $field->name->value, iterator_to_array($this->type()->definition->fields)));
    }

    private function change(TypeDefinition $definition, string $name = 'customer', DefinitionLock $lock = new FreeLock(), ?ExpectedVersion $expected = null): void
    {
        $changes = new class implements ChangeReader {
            public function newest(Type $type): ChangeNumber
            {
                return new ChangeNumber(7);
            }

            public function list(Type $type, PageSize $size, ?ChangeNumber $after): ObjectChanges
            {
                return new ObjectChanges();
            }
        };
        new ChangeType(new GetType($this->types), $lock, $this->types, new ReferencedTypes($this->types, $this->objects), $changes, $this->steps, $this->steps, new FindAffectedProfiles(new InMemoryProfiles(new InMemoryTokens())), new MockClock('2026-12-31 10:00:00'), new RememberedChanges())(new TypeName($name), $definition, $expected);
    }

    private function know(TypeDefinition $definition): void
    {
        $type = Type::define($this->types->nextId(), $definition, new \DateTimeImmutable('2026-12-29'));
        $type->activate();
        $this->types->save($type);
        $this->objects->know($type);
    }

    private function type(): Type
    {
        return $this->types->find(new TypeName('customer')) ?? self::fail('The type is not there.');
    }

    /**
     * @param array<\Ingot\Error\MappingError> $findings
     *
     * @return list<string>
     */
    private static function pointers(array $findings): array
    {
        return array_values(array_map(static fn($finding): string => $finding->pointer->toString(), $findings));
    }
}
