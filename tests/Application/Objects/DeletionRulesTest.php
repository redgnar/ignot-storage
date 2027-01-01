<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\DeleteObject;
use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\GetReferrers;
use App\Application\Objects\ObjectDocument;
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
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class DeletionRulesTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $reference = static fn(string $name, string $to, string $rule = 'refuse'): \stdClass => self::field(['name' => $name, 'kind' => 'reference', 'to' => $to, 'on_delete' => $rule, 'required' => $rule === 'cascade']);
        $this->defineType('customer', [self::field([]), $reference('parent', 'customer', 'clear')]);
        $this->defineType('address', [$reference('customer', 'customer', 'cascade')]);
        $this->defineType('note', [$reference('address', 'address', 'cascade'), $reference('author', 'customer')]);
        $this->defineType('order', [$reference('customer', 'customer'), $reference('address', 'address', 'clear'), $reference('payer', 'customer', 'clear')]);
        $tags = self::field(['name' => 'tags', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'text']]);
        $this->defineType('folder', [$reference('customer', 'customer', 'cascade'), $tags]);
        $this->defineType('shelf', [$reference('customer', 'customer', 'clear'), $tags]);
        $this->write('customer', 1);
        $this->write('customer', 2);
    }

    public function testWhatDependsOnAnObjectGoesWithItAndOthersLoseTheirReference(): void
    {
        // GIVEN
        $this->write('address', 11, ['customer' => 1]);
        $this->write('address', 12, ['customer' => 1]);
        $this->write('address', 13, ['customer' => 2]);
        $this->write('note', 21, ['address' => 11, 'author' => 1]);
        $this->write('order', 31, ['customer' => 2, 'address' => 12, 'payer' => 1]);
        $this->write('order', 32, ['address' => 13]);
        $before = \count($this->objects->changes);

        // WHEN
        $revision = $this->delete('customer', 1);

        // THEN
        self::assertSame(2, $revision);
        self::assertSame(['delete address 2', 'delete address 2', 'delete customer 2', 'delete note 2', 'update order 2'], \array_slice($this->objects->changes, $before));
        self::assertSame(\sprintf('{"customer":"%s"}', self::id(2)), $this->content('order', 31));
        self::assertSame(\sprintf('{"address":"%s"}', self::id(13)), $this->content('order', 32));
        self::assertNull($this->content('note', 21));
    }

    public function testOneThatHasToStayKeepsEverything(): void
    {
        // GIVEN
        $this->write('address', 11, ['customer' => 1]);
        $this->write('order', 31, ['payer' => 1]);
        $this->write('note', 21, ['address' => 11, 'author' => 2]);
        $this->write('address', 12, ['customer' => 2]);
        $this->write('note', 22, ['address' => 12, 'author' => 1]);
        $before = \count($this->objects->changes);

        try {
            // WHEN
            $this->delete('customer', 1);
            self::fail('The object was deleted.');
        } catch (ObjectReferenced $refusal) {
            // THEN
            $kept = [];

            foreach ($refusal->referrers as $referrers) {
                $kept[] = $referrers->field->type->definition->name->value . ' ' . $referrers->field->field->path();
                self::assertEquals([new ObjectId(self::id(22))], iterator_to_array($referrers->ids, false));
            }

            self::assertSame(['note author'], $kept);
        }

        self::assertCount($before, $this->objects->changes);
    }

    public function testWhatGoesTooDoesNotHideWhatHasToStay(): void
    {
        // GIVEN
        $this->write('address', 11, ['customer' => 1]);
        $this->write('address', 12, ['customer' => 2]);

        foreach (range(21, 32) as $number) {
            $this->write('note', $number, ['address' => 11, 'author' => 1]);
        }

        $this->write('note', 33, ['address' => 12, 'author' => 1]);

        // THEN
        $this->expectException(ObjectReferenced::class);

        // WHEN
        $this->delete('customer', 1);
    }

    public function testReferrersAreNamedFieldByField(): void
    {
        // GIVEN
        $this->write('customer', 1, ['parent' => 1]);
        $this->write('address', 11, ['customer' => 1]);
        $this->write('note', 21, ['address' => 11, 'author' => 2]);

        foreach (range(31, 41) as $number) {
            $this->write('order', $number, ['payer' => 1]);
        }

        // WHEN
        $found = [];

        foreach ($this->referrers('customer', 1) as $referrers) {
            $found[] = \sprintf('%s %s %s %d', $referrers->field->type->definition->name->value, $referrers->field->field->path(), $referrers->field->onDelete->value, \count($referrers->ids));
        }

        // THEN
        self::assertEqualsCanonicalizing(['customer parent clear 0', 'address customer cascade 1', 'note author refuse 0', 'order customer refuse 0', 'order payer clear 10'], $found);
    }

    public function testReferrersThatWhoReadsCannotSeeAreLeftOut(): void
    {
        // GIVEN
        $this->write('address', 11, ['customer' => 1]);
        $this->write('order', 31, ['payer' => 1]);
        $this->write('order', 32, ['payer' => 1, 'customer' => 2]);

        // WHEN
        $found = [];

        foreach ($this->referrers('customer', 1, Readers::with(['customer' => [], 'order' => \sprintf("customer == '%s'", self::id(2))])) as $referrers) {
            $found[$referrers->field->type->definition->name->value . ' ' . $referrers->field->field->path()] = array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($referrers->ids, false));
        }

        // THEN
        self::assertEqualsCanonicalizing(['customer parent' => [], 'order customer' => [], 'order payer' => [self::id(32)]], $found);
    }

    public function testAnObjectThatIsNotVisibleHasNoReferrers(): void
    {
        // THEN
        $this->expectException(ObjectNotFound::class);

        // WHEN
        $this->referrers('customer', 1, Readers::with(['customer' => 'parent != null']));
    }

    public function testADeletedObjectHasNoReferrers(): void
    {
        // GIVEN
        $this->delete('customer', 1);

        // THEN
        $this->expectException(ObjectIsDeleted::class);

        // WHEN
        $this->referrers('customer', 1);
    }

    public function testAnObjectThatNeverWasHasNoReferrers(): void
    {
        // THEN
        $this->expectException(ObjectNotFound::class);

        // WHEN
        $this->referrers('customer', 9);
    }

    public function testADeletionChangesAThousandObjectsAtMost(): void
    {
        // GIVEN
        foreach (range(11, 509) as $number) {
            $this->write('address', $number, ['customer' => 1]);
        }

        foreach (range(1001, 1501) as $number) {
            $this->write('order', $number, ['payer' => 1]);
        }

        // WHEN
        try {
            $this->delete('customer', 1);
            self::fail('The object was deleted.');
        } catch (DeletionTooLarge $refusal) {
            self::assertStringContainsString('more than 1000 objects', $refusal->getMessage());
        }

        $this->delete('order', 1501);

        // THEN
        self::assertSame(2, $this->delete('customer', 1));
    }

    #[TestWith(['folder'])]
    #[TestWith(['shelf'])]
    public function testADeletionChangesObjectsOfAHundredThousandValuesAtMost(string $pointing): void
    {
        // GIVEN
        // With the reference and the list, each has 1000 values.
        $tags = array_fill(0, 998, 'x');

        foreach (range(1, 100) as $number) {
            $this->write($pointing, $number, ['customer' => 1], ['tags' => $tags]);
        }

        $this->write($pointing, 101, ['customer' => 1]);

        // WHEN
        try {
            $this->delete('customer', 1);
            self::fail('The object was deleted.');
        } catch (DeletionTooLarge $refusal) {
            self::assertStringContainsString('more than 100000 values', $refusal->getMessage());
        }

        $this->delete($pointing, 101);

        // THEN
        self::assertGreaterThan(1, $this->delete('customer', 1));
    }

    /** @param list<\stdClass> $fields */
    private function defineType(string $name, array $fields): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => $fields])), new \DateTimeImmutable());
        $type->activate();
        $this->types->save($type);
    }

    /**
     * @param array<string, int> $references
     * @param array<string, mixed> $values
     */
    private function write(string $type, int $number, array $references = [], array $values = []): void
    {
        $json = json_encode((object) (array_map(self::id(...), $references) + $values), \JSON_THROW_ON_ERROR);
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving(), new MockClock())(new TypeName($type), new ObjectId(self::id($number)), new ObjectDocument($json), new CallerIdentity('anna'));
    }

    private function delete(string $type, int $number): int
    {
        return new DeleteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects, new NoFormerOwners(), new InMemoryFiles(), new MockClock())(new TypeName($type), new ObjectId(self::id($number)), false, new CallerIdentity('jan'))->value;
    }

    /** @return iterable<\App\Application\Objects\FieldReferrers> */
    private function referrers(string $type, int $number, ?Reader $reader = null): iterable
    {
        return new GetReferrers(new VisibleTypes(new GetType($this->types)), $this->objects, $this->objects, $this->objects)($reader ?? Readers::ofAll('customer', 'address', 'note', 'order', 'folder', 'shelf'), new TypeName($type), new ObjectId(self::id($number)));
    }

    private function content(string $type, int $number): ?string
    {
        return $this->objects->find(new GetType($this->types)(new TypeName($type)), new ObjectId(self::id($number)))?->content?->toJson();
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
