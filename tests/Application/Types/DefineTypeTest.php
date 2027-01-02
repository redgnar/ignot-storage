<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\DefineType;
use App\Application\Types\ReferencedTypes;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\FreeLock;
use App\Tests\Application\Types\Fake\InMemoryTables;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Application\Types\Fake\RememberedChanges;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\Error\MappingError;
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
        $this->defineType = new DefineType(new FreeLock(), $this->types, $this->tables, new ReferencedTypes($this->types, new InMemoryObjects()), new MockClock('2026-12-29 10:00:00'), new RememberedChanges());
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

    public function testATypePointsOnlyAtTypesThatAreThere(): void
    {
        // GIVEN
        $this->interrupt(self::parse([self::field([])]));
        ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => 'product'])));
        $reference = static fn(string $name, string $to): \stdClass => self::field(['name' => $name, 'kind' => 'reference', 'to' => $to]);
        $definition = new TypeDefinitionParser()->parse(self::document(['name' => 'order', 'fields' => [
            self::field([]),
            $reference('product', 'product'),
            $reference('previous', 'order'),
            $reference('customer', 'customer'),
            self::field(['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::field([]), $reference('depot', 'place')]]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$reference('seller', 'seller')]]]),
            self::field(['name' => 'related', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'offer']]),
        ]]));

        try {
            // WHEN
            ($this->defineType)($definition);
            self::fail('The definition was accepted.');
        } catch (DefinitionNotValid $refusal) {
            // THEN
            self::assertSame(
                ['/fields/3/to "customer"', '/fields/4/fields/1/to "place"', '/fields/5/of/fields/0/to "seller"', '/fields/6/of/to "offer"'],
                array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . json_encode($finding->input), $refusal->findings->errors),
            );
            self::assertNull($this->types->find(new TypeName('order')));
        }
    }

    public function testWhatIsDeletedWithSomethingErasableHasToBeErasable(): void
    {
        // GIVEN
        ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => 'person', 'erasable' => true])));
        ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => 'product'])));
        $define = function (string $name, string $to, string $rule, bool $erasable): void {
            $reference = self::field(['name' => 'owner', 'kind' => 'reference', 'to' => $to, 'on_delete' => $rule, 'required' => $rule === 'cascade']);
            ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => $name, 'erasable' => $erasable, 'fields' => [self::field([]), $reference]])));
        };

        // WHEN
        $define('address', 'person', 'cascade', true);
        $define('part', 'product', 'cascade', false);
        $define('visit', 'person', 'clear', false);
        $define('branch', 'branch', 'cascade', true);

        try {
            $define('phone', 'person', 'cascade', false);
            self::fail('The definition was accepted.');
        } catch (DefinitionNotValid $refusal) {
            // THEN
            self::assertSame(
                ['/fields/1/on_delete definition.not_erasable "cascade"'],
                array_map(static fn(MappingError $finding): string => \sprintf('%s %s %s', $finding->pointer->toString(), $finding->code, json_encode($finding->input)), $refusal->findings->errors),
            );
        }
    }

    public function testWhatDependsOnATypeIsNotNamedLikeOneOfItsFields(): void
    {
        // GIVEN
        ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => 'person', 'erasable' => true, 'fields' => [self::field(['name' => 'phone'])]])));
        $define = function (string $name, string $to, string $rule): void {
            $reference = self::field(['name' => $name === 'node' ? 'node' : 'owner', 'kind' => 'reference', 'to' => $to, 'on_delete' => $rule, 'required' => $rule === 'cascade']);
            ($this->defineType)(new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => [$reference]])));
        };
        $refused = [];

        foreach ([['phone', 'person'], ['node', 'node'], ['id', 'person']] as [$name, $to]) {
            try {
                // WHEN
                $define($name, $to, 'cascade');
                self::fail('The definition was accepted.');
            } catch (DefinitionNotValid $refusal) {
                foreach ($refusal->findings as $finding) {
                    $refused[] = \sprintf('%s %s %s', $finding->pointer->toString(), $finding->code, json_encode($finding->input));
                }
            }
        }

        // THEN
        $notErasable = '/fields/0/on_delete definition.not_erasable "cascade"';
        self::assertSame([$notErasable, '/name definition.name_taken "phone"', '/name definition.name_taken "node"', $notErasable, '/name definition.name_taken "id"'], $refused);
        $define('phone', 'person', 'refuse');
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
