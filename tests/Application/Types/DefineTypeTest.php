<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\DefineType;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Tests\Application\Types\Fake\FreeLock;
use App\Tests\Application\Types\Fake\InMemoryTables;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

final class DefineTypeTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryTables $tables;

    private DefineType $defineType;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->tables = new InMemoryTables();
        $this->defineType = new DefineType(new FreeLock(), $this->types, $this->tables, new MockClock('2026-12-29 10:00:00'));
    }

    public function testItCreatesTheTableAndActivatesTheType(): void
    {
        // GIVEN
        $definition = self::parse([self::field([])]);

        // WHEN
        ($this->defineType)($definition);

        // THEN
        $type = $this->types->find(new TypeName('customer'));
        self::assertTrue($type?->isActive());
        self::assertSame('2026-12-29 10:00:00', $type->createdAt->format('Y-m-d H:i:s'));
        self::assertSame(['customer 1' => $definition], $this->tables->tables);
    }

    public function testRepeatingItChangesNothing(): void
    {
        // GIVEN
        ($this->defineType)(self::parse([self::field([])]));

        // WHEN
        ($this->defineType)(self::parse([self::field([])]));

        // THEN
        self::assertSame(1, $this->tables->created);
    }

    public function testAnotherDefinitionUnderATakenNameLeavesTheTypeAlone(): void
    {
        // GIVEN
        $definition = self::parse([self::field([])]);
        ($this->defineType)($definition);

        // WHEN
        try {
            ($this->defineType)(self::parse([self::field(['required' => true])]));
            self::fail('The second definition was accepted.');
        } catch (TypeAlreadyDefined) {
        }

        // THEN
        self::assertSame(['customer 1' => $definition], $this->tables->tables);
        self::assertSame($definition, $this->types->find(new TypeName('customer'))?->definition);
    }

    public function testRepeatingItFinishesWhatWasInterrupted(): void
    {
        // GIVEN
        $this->interrupt(self::parse([self::field([])]));
        self::assertFalse($this->types->find(new TypeName('customer'))?->isActive());

        // WHEN
        ($this->defineType)(self::parse([self::field([])]));

        // THEN
        self::assertTrue($this->types->find(new TypeName('customer'))?->isActive());
    }

    public function testAnotherDefinitionReplacesAnInterruptedOne(): void
    {
        // GIVEN
        $this->interrupt(self::parse([self::field([])]));
        $definition = self::parse([self::field(['required' => true])]);

        // WHEN
        ($this->defineType)($definition);

        // THEN
        self::assertSame(['customer 1' => $definition], $this->tables->tables);
        self::assertSame($definition, $this->types->find(new TypeName('customer'))?->definition);
    }

    private function interrupt(TypeDefinition $definition): void
    {
        $this->tables->breaks = true;

        try {
            ($this->defineType)($definition);
            self::fail('Nothing interrupted it.');
        } catch (\RuntimeException) {
            $this->tables->breaks = false;
        }
    }
}
