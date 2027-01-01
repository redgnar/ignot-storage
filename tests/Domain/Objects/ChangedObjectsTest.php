<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;

final class ChangedObjectsTest extends DefinitionTestCase
{
    public function testANewObjectIsKnownUntilItIsSaved(): void
    {
        // GIVEN
        $type = self::type();
        $object = self::object($type, 1);

        // WHEN
        $new = ChangedObject::of($type, $object);
        $object->releaseEvents();
        $saved = ChangedObject::of($type, $object);
        $object->delete(self::authorship());
        $deleted = ChangedObject::of($type, $object);

        // THEN
        self::assertSame([true, false, false], [$new->isNew, $saved->isNew, $deleted->isNew]);
        self::assertSame($object, $new->object());
    }

    public function testAnObjectThatIsChangedLaterIsNotAskedForBefore(): void
    {
        // GIVEN
        $type = self::type();
        $asked = 0;
        $later = ChangedObject::later($type, new ObjectId(self::id(2)), static function () use (&$asked): null {
            ++$asked;

            return null;
        });

        // WHEN
        $objects = new ChangedObjects(...['b' => ChangedObject::of($type, self::object($type, 3)), 'a' => $later]);

        // THEN
        self::assertSame([0, false], [$asked, $later->isNew]);
        self::assertSame([0, 1], array_keys(iterator_to_array($objects)));
        self::assertTrue($objects->keys()->has(new TypeName('unit'), new ObjectId(self::id(2))));
        self::assertCount(2, $objects->keys());
        self::assertNull($later->object());
        self::assertSame(1, $asked);
    }

    public function testFilesOfSeveralObjectsAreTogether(): void
    {
        // GIVEN
        $ids = static fn(int ...$numbers): FileIds => new FileIds(...array_map(static fn(int $number): FileId => new FileId(self::id($number)), $numbers));

        // THEN
        self::assertEquals($ids(1, 2, 3, 4), $ids(1, 2)->with($ids(3, 2), $ids(4)));
        self::assertEquals($ids(1), $ids(1)->with());
    }

    private static function type(): Type
    {
        return Type::define(new TypeId(self::id(9)), new TypeDefinitionParser()->parse(self::document(['name' => 'unit', 'fields' => [self::field(['name' => 'title'])]])), new \DateTimeImmutable());
    }

    private static function object(Type $type, int $number): DataObject
    {
        return DataObject::create(new ObjectId(self::id($number)), ObjectContentParser::parse($type->definition->fields, '{}'), self::authorship());
    }

    private static function authorship(): Authorship
    {
        return new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable());
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
