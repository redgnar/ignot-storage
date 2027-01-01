<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Access\VisibleTypes;
use App\Application\Objects\DeleteObject;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\TypeNotErasable;
use App\Application\Objects\GetObject;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\ReadSelection;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Objects\WriteObject;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Objects\Fake\NoFormerOwners;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

final class DeleteObjectTest extends DefinitionTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->defineType(['name' => 'person', 'erasable' => true]);
        $this->defineType(['name' => 'order', 'fields' => [self::field(['name' => 'customer', 'kind' => 'reference', 'to' => 'customer'])]]);
        $this->defineType(['name' => 'customer', 'fields' => [self::field(['name' => 'parent', 'kind' => 'reference', 'to' => 'customer'])]]);
    }

    public function testADeletedObjectIsGone(): void
    {
        // GIVEN
        $this->write('customer', '{}');

        // WHEN
        $revisions = [$this->delete('customer'), $this->delete('customer')];

        // THEN
        self::assertSame([2, 2], $revisions);
        self::assertSame(['create customer 1', 'delete customer 2'], $this->objects->changes);
        $this->expectException(ObjectIsDeleted::class);
        new GetObject(new VisibleTypes(new GetType($this->types)), new SelectionParser(new VisibleTypes(new GetType($this->types)), $this->objects), new ReadSelection($this->objects), $this->objects)(Readers::ofAll('customer'), new TypeName('customer'), new ObjectId(self::ID));
    }

    public function testWhatIsPointedAtIsNotDeleted(): void
    {
        // GIVEN
        $this->write('customer', '{}');
        $this->write('order', \sprintf('{"customer": "%s"}', self::ID));

        try {
            // WHEN
            $this->delete('customer');
            self::fail('The object was deleted.');
        } catch (ObjectReferenced $refusal) {
            // THEN
            foreach ($refusal->referrers as $referrers) {
                self::assertSame(['order', 'customer', 1], [$referrers->field->type->definition->name->value, $referrers->field->field->path(), \count($referrers->ids)]);
            }
        }

        $this->delete('order');
        self::assertSame(2, $this->delete('customer'));
    }

    public function testAnObjectThatPointsAtItselfCanBeDeleted(): void
    {
        // GIVEN
        $this->write('customer', \sprintf('{"parent": "%s"}', self::ID));

        // THEN
        self::assertSame(2, $this->delete('customer'));
    }

    public function testOnlyAnErasableTypeAllowsErasing(): void
    {
        // GIVEN
        $this->write('person', '{}');
        $this->write('customer', '{}');

        // WHEN
        $erased = $this->delete('person', erase: true);

        // THEN
        self::assertSame(2, $erased);
        self::assertSame('erase person 2', $this->objects->changes[2]);
        $this->expectException(TypeNotErasable::class);
        $this->delete('customer', erase: true);
    }

    public function testAnObjectThatNeverWasIsNotDeleted(): void
    {
        // THEN
        $this->expectException(ObjectNotFound::class);

        // WHEN
        $this->delete('customer');
    }

    /** @param array<string, mixed> $members */
    private function defineType(array $members): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document($members)), new \DateTimeImmutable());
        $type->activate();
        $this->types->save($type);
    }

    private function write(string $type, string $json): void
    {
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving(), new MockClock())(new TypeName($type), new ObjectId(self::ID), new ObjectDocument($json), new CallerIdentity('anna'));
    }

    private function delete(string $type, bool $erase = false): int
    {
        return new DeleteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects, new NoFormerOwners(), new InMemoryFiles(), new MockClock())(new TypeName($type), new ObjectId(self::ID), $erase, new CallerIdentity('jan'))->value;
    }
}
