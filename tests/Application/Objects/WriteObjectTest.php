<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\KeepRevision;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\WriteObject;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectNotValid;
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
        $this->activate($this->defineType());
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

    public function testATypeThatIsNotVersionedKeepsNoRevision(): void
    {
        // WHEN
        $this->write('{"status": "new"}', 'anna');
        $this->write('{"status": "paid"}', 'anna', KeepRevision::No);

        // THEN
        self::assertSame([], $this->objects->revisions);
    }

    public function testATypeThatIsNotVersionedRefusesToKeepOne(): void
    {
        try {
            // WHEN
            $this->write('{"status": "new"}', 'anna', KeepRevision::Yes);
            self::fail('The write was accepted.');
        } catch (TypeNotVersioned) {
            // THEN
            self::assertSame([], $this->objects->changes);
        }
    }

    public function testAVersionedTypeKeepsARevisionUnlessToldNotTo(): void
    {
        // GIVEN
        $this->activate($this->defineType(versioned: true));

        // WHEN
        $this->write('{"status": "new"}', 'anna');
        $this->write('{"status": "draft"}', 'jan', KeepRevision::No);
        $this->write('{"status": "paid"}', 'ewa', KeepRevision::Yes);

        // THEN
        self::assertSame(['1 anna {"status":"new"}', '3 ewa {"status":"paid"}'], $this->objects->revisions);
    }

    public function testAStateKeptAfterwardsIsNotAChangeAndStaysWithWhoMadeIt(): void
    {
        // GIVEN
        $this->activate($this->defineType(versioned: true));
        $this->write('{"status": "draft"}', 'anna', KeepRevision::No);

        // WHEN
        $this->write('{"status": "draft"}', 'jan');
        $this->write('{"status": "draft"}', 'jan');

        // THEN
        self::assertSame(['create customer 1'], $this->objects->changes);
        self::assertSame(['1 anna {"status":"draft"}'], $this->objects->revisions);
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

    private function defineType(bool $versioned = false): Type
    {
        return Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['versioned' => $versioned])), $this->clock->now());
    }

    private function activate(Type $type): void
    {
        $type->activate();
        $this->types->save($type);
    }

    private function write(string $json, string $caller, KeepRevision $keepRevision = KeepRevision::ByDefault): bool
    {
        return new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->clock)(
            new TypeName('customer'),
            new ObjectId(self::ID),
            new ObjectDocument($json),
            new CallerIdentity($caller),
            $keepRevision,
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
