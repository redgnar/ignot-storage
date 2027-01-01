<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Objects\TakenValue;
use App\Application\Objects\WriteObject;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

final class WriteObjectTest extends DefinitionTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->clock = new MockClock('2026-12-29 10:00:00');
        $type = $this->defineType();
        $type->activate();
        $this->types->save($type);
    }

    public function testAnObjectIsCreatedThenChanged(): void
    {
        // WHEN
        $first = $this->write('{"status": "new"}', 'anna');
        $this->clock->modify('+1 hour');
        $second = $this->write('{"status": "paid"}', 'jan');

        // THEN
        self::assertSame([true, false], [$first, $second]);
        self::assertSame(['create customer 1', 'update customer 2'], $this->objects->changes);
        $object = $this->stored();
        self::assertSame(['anna', '10:00'], [$object->created->by->value, $object->created->at->format('H:i')]);
        self::assertSame(['jan', '11:00'], [$object->changed->by->value, $object->changed->at->format('H:i')]);
    }

    public function testAWriteThatWaitedForAChangeOfItsTypeKnowsTheNewDefinition(): void
    {
        // GIVEN
        $changed = $this->types->find(new TypeName('customer')) ?? self::fail('The type is not there.');
        $changed->change(self::parse([self::field([]), self::field(['name' => 'note'])]), $this->clock->now());
        $waiting = new class ($this->types, $changed) implements WriteTransaction {
            public function __construct(private readonly InMemoryTypes $types, private readonly Type $changed) {}

            public function run(callable $work, ?TypeName $type = null): mixed
            {
                $this->types->save($this->changed);

                return $work();
            }
        };

        // WHEN
        $created = $this->write('{"note": "x"}', 'jan', transaction: $waiting);

        // THEN
        self::assertTrue($created);
    }

    public function testRepeatingAWriteChangesNothing(): void
    {
        // GIVEN
        $this->write('{"status": "new"}', 'anna');

        // WHEN
        $created = $this->write('{"status": "new"}', 'jan');

        // THEN
        self::assertFalse($created);
        self::assertSame(['create customer 1'], $this->objects->changes);
        self::assertSame('anna', $this->stored()->changed->by->value);
    }

    public function testAnObjectThatDoesNotFitItsTypeIsNotWritten(): void
    {
        try {
            // WHEN
            $this->write('{"status": 1}', 'anna');
            self::fail('The object was accepted.');
        } catch (ObjectNotValid) {
            // THEN
            self::assertSame([], $this->objects->changes);
        }
    }

    public function testATypeThatIsNotActiveHasNoObjects(): void
    {
        // GIVEN
        $this->types->save($this->defineType());

        // THEN
        $this->expectException(TypeNotFound::class);

        // WHEN
        $this->write('{}', 'anna');
    }

    public function testWhatAnObjectPointsAtHasToBeThere(): void
    {
        // GIVEN
        $other = substr(self::ID, 0, -1) . '2';
        $type = Type::define($this->types->nextId(), self::parse([self::field(['name' => 'same', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'customer']])]), $this->clock->now());
        $type->activate();
        $this->types->save($type);

        try {
            // WHEN
            $this->write(json_encode(['same' => [self::ID, $other]], \JSON_THROW_ON_ERROR), 'anna');
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertCount(1, $refusal->findings);
            self::assertSame(['/same/1', 'object.no_such_target', $other], [$refusal->findings->errors[0]->pointer->toString(), $refusal->findings->errors[0]->code, $refusal->findings->errors[0]->input]);
            self::assertSame([], $this->objects->changes);
        }

        self::assertTrue($this->write(json_encode(['same' => [self::ID]], \JSON_THROW_ON_ERROR), 'anna'));
    }

    public function testOnlyTheObjectOfItsOwnTypeIsItself(): void
    {
        // GIVEN
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => 'order', 'fields' => [self::field(['name' => 'customer', 'kind' => 'reference', 'to' => 'customer'])]])), $this->clock->now());
        $type->activate();
        $this->types->save($type);

        // THEN
        $this->expectException(ObjectNotValid::class);

        // WHEN
        $this->write(json_encode(['customer' => self::ID], \JSON_THROW_ON_ERROR), 'anna', 'order');
    }

    public function testAValueOfAnotherObjectIsRefusedAndNothingIsWritten(): void
    {
        // GIVEN
        $fields = ['fields' => [self::field(['name' => 'number', 'max_length' => 20, 'filterable' => true]), self::field(['name' => 'unit', 'max_length' => 20, 'filterable' => true]), self::field(['name' => 'year', 'kind' => 'integer', 'filterable' => true])]];
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => 'contract', 'unique' => [['number'], ['unit', 'year', 'number']]] + $fields)), $this->clock->now());
        $type->activate();
        $this->types->save($type);
        $content = ObjectContentParser::parse($type->definition->fields, '{"number": "1", "unit": "north", "year": 2026}');
        $holder = new ObjectId(substr(self::ID, 0, -1) . '2');
        $this->objects->save($type, DataObject::create($holder, $content, new Authorship(new CallerIdentity('jan'), $this->clock->now())));

        // WHEN
        try {
            $this->write('{"number": "1", "unit": "north", "year": 2026}', 'anna', 'contract');
            self::fail('The object was accepted.');
        } catch (ValueTaken $refusal) {
        }

        // THEN
        self::assertNull($this->objects->find($type, new ObjectId(self::ID)));
        self::assertSame([
            \sprintf('/number The object "%s" has the same value in "number".', $holder->value),
            \sprintf('/unit The object "%s" has the same values in "unit", "year" and "number".', $holder->value),
        ], array_map(static fn(TakenValue $value): string => $value->finding()->pointer->toString() . ' ' . $value->finding()->message, iterator_to_array($refusal->values)));

        // WHEN
        $this->write('{"number": "2", "unit": "north", "year": 2026}', 'anna', 'contract');

        // THEN
        self::assertNotNull($this->objects->find($type, new ObjectId(self::ID)));
    }

    public function testNotEveryMissingTargetIsNamed(): void
    {
        // GIVEN
        $list = static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'reference', 'to' => 'customer']]);
        $type = Type::define($this->types->nextId(), self::parse([$list('one'), $list('two')]), $this->clock->now());
        $type->activate();
        $this->types->save($type);
        $missing = array_fill(0, 1000, substr(self::ID, 0, -1) . '2');

        // THEN
        foreach (['{"one": %s}', '{"one": %1$s, "two": %1$s}'] as $document) {
            try {
                // WHEN
                $this->write(\sprintf($document, json_encode($missing, \JSON_THROW_ON_ERROR)), 'anna');
                self::fail('The object was accepted.');
            } catch (ObjectNotValid $refusal) {
                self::assertCount(1000, $refusal->findings);
            }
        }
    }

    private function defineType(): Type
    {
        return Type::define($this->types->nextId(), self::parse([self::field([])]), $this->clock->now());
    }

    private function write(string $json, string $caller, string $type = 'customer', ?WriteTransaction $transaction = null): bool
    {
        return new WriteObject(new GetType($this->types), $transaction ?? new ImmediateTransaction(), $this->objects, $this->objects->saving(), $this->clock)(
            new TypeName($type),
            new ObjectId(self::ID),
            new ObjectDocument($json),
            new CallerIdentity($caller),
        )->created;
    }

    private function stored(): DataObject
    {
        $type = $this->types->find(new TypeName('customer'));
        self::assertNotNull($type);
        $object = $this->objects->find($type, new ObjectId(self::ID));
        self::assertNotNull($object);

        return $object;
    }
}
