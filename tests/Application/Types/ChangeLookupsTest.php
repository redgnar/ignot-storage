<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\ChangeLookups;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\SentLookups;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Types\Fake\FreeLock;
use App\Tests\Application\Types\Fake\InMemoryIndexes;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Application\Types\Fake\RememberedChanges;
use App\Tests\Application\Types\Fake\StepByStep;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

final class ChangeLookupsTest extends DefinitionTestCase
{
    private const string LOOKUPS = '{"lookups": [{"equal": ["a", "b"]}]}';

    private InMemoryTypes $types;

    private InMemoryIndexes $indexes;

    private ChangeLookups $changeLookups;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->indexes = new InMemoryIndexes();
        $this->changeLookups = new ChangeLookups(new GetType($this->types), new TypeDefinitionParser(), new FreeLock(), $this->types, new StepByStep(), $this->indexes, new MockClock(), new RememberedChanges());
        $type = Type::define($this->types->nextId(), self::parse(array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'integer', 'filterable' => true]), ['a', 'b'])), new \DateTimeImmutable('2026-12-31'));
        $type->activate();
        $this->types->save($type);
    }

    public function testTheTypeKeepsItsVersionAndItsOtherParts(): void
    {
        // GIVEN
        $before = $this->type();

        // WHEN
        ($this->changeLookups)(new TypeName('customer'), new SentLookups(self::LOOKUPS));
        $after = $this->type();
        ($this->changeLookups)(new TypeName('customer'), new SentLookups('{"lookups": []}'));

        // THEN
        self::assertCount(1, $after->definition->lookups);
        self::assertSame('1.0', $after->version->toString());
        self::assertTrue($this->type()->definition->equals($before->definition));
        self::assertSame(['build 1', 'drop others than 1', 'build 0', 'drop others than 0'], $this->indexes->calls);
    }

    public function testATypeNeverNamesALookupWithoutAnIndex(): void
    {
        // GIVEN
        $this->indexes->breaks = true;

        // WHEN
        try {
            ($this->changeLookups)(new TypeName('customer'), new SentLookups(self::LOOKUPS));
            self::fail('Nothing interrupted it.');
        } catch (\RuntimeException) {
        }

        // THEN
        self::assertCount(0, $this->type()->definition->lookups);
        self::assertSame([], $this->indexes->calls);
    }

    public function testWhatTheTypeCannotHaveIsRefused(): void
    {
        try {
            // WHEN
            ($this->changeLookups)(new TypeName('customer'), new SentLookups('{"lookups": [{"equal": ["a", "x"]}]}'));
            self::fail('The lookup was accepted.');
        } catch (DefinitionNotValid $refusal) {
            // THEN
            self::assertSame(['/lookups/0/equal/1'], array_map(static fn($finding): string => (string) $finding->pointer, $refusal->findings->errors));
            self::assertSame([], $this->indexes->calls);
        }
    }

    public function testAFieldThatChangedWhileItWaitedIsRefused(): void
    {
        // GIVEN
        $changed = $this->type();
        $changed->change(self::parse([self::field(['name' => 'a', 'kind' => 'integer', 'filterable' => true]), self::field(['name' => 'b', 'kind' => 'integer'])]), new \DateTimeImmutable('2026-12-31'));
        $waiting = new class (fn() => $this->types->save($changed)) implements DefinitionLock {
            /** @param \Closure(): void $meanwhile */
            public function __construct(private readonly \Closure $meanwhile) {}

            public function hold(callable $work): void
            {
                ($this->meanwhile)();
                $work();
            }

            public function holdForLong(callable $work): void
            {
                $this->hold($work);
            }
        };

        // THEN
        $this->expectException(DefinitionNotValid::class);

        // WHEN
        new ChangeLookups(new GetType($this->types), new TypeDefinitionParser(), $waiting, $this->types, new StepByStep(), $this->indexes, new MockClock(), new RememberedChanges())(new TypeName('customer'), new SentLookups(self::LOOKUPS));
    }

    public function testATypeThatIsNotThereIsRefused(): void
    {
        // THEN
        $this->expectException(TypeNotFound::class);

        // WHEN
        ($this->changeLookups)(new TypeName('nothing'), new SentLookups(self::LOOKUPS));
    }

    public function testWhatIsSentHasALimit(): void
    {
        // GIVEN
        $largest = new SentLookups(str_repeat(' ', SentLookups::MAX_BYTES));

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new SentLookups($largest->json . ' ');
    }

    private function type(): Type
    {
        return $this->types->find(new TypeName('customer')) ?? self::fail('The type is not there.');
    }
}
